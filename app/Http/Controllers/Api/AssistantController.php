<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\OpenCodeDispatch;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantTasks;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Projects\Services\MonorepoService;
use App\Http\Controllers\Controller;
use App\Jobs\CollectOpenCodeTask;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the voice assistant's `projects` MCP server talks to
 * (agent-runner/src/mcp/projects.mjs). Same shared-token auth as the
 * hook endpoints. Never exposes the assistant's own row.
 */
class AssistantController extends Controller
{
    public function __construct(
        private readonly DispatchSessionService $dispatcher,
        private readonly SessionLiveness $liveness,
        private readonly AssistantTasks $tasks,
        private readonly OpenCodeDispatch $openCode,
    ) {}

    public function index(): JsonResponse
    {
        $this->liveness->reconcile();

        $projects = Project::query()
            ->userProjects()
            ->with(['parent', 'latestSession'])
            ->orderBy('name')
            ->get();

        // Monorepo (pasta sem .git): quem está dentro e que repositórios tem.
        $monorepo = app(MonorepoService::class);
        $ownerOf = [];
        foreach ($monorepo->members($projects->whereNull('parent_project_id')) as $owner => $ids) {
            foreach ($ids as $id) {
                $ownerOf[$id] = $projects->firstWhere('id', $owner)?->name;
            }
        }

        $projects = $projects->map(fn (Project $project) => [
            ...$this->present($project),
            'inside' => $ownerOf[$project->id] ?? null,
            'repos' => $monorepo->repoNames($project),
        ]);

        return response()->json(['projects' => $projects]);
    }

    public function show(Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $project->load(['parent', 'latestSession']);

        return response()->json([
            ...$this->present($project),
            // Resposta de tarefa grande se lê por get_task; aqui só o começo.
            'last_message' => Str::limit((string) $project->latestSession?->last_message, 6000),
            'files_changed' => $project->latestSession?->files_changed ?? [],
        ]);
    }

    /**
     * Vira uma tarefa (AssistantTasks): abre o terminal do projeto se
     * precisar e digita a instrução embrulhada (subagente + marca de
     * concluída). Projeto no meio de um turno recebe igual: `claude`
     * enfileira o que é digitado.
     */
    public function instruct(Request $request, Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $data = $request->validate([
            'text' => ['required', 'string', 'max:100000'],
            // Próximo passo combinado com o usuário pra quando o projeto
            // responder (ex.: repassar a resposta pra outro projeto).
            'then' => ['nullable', 'string', 'max:5000'],
            // plan = reabre o projeto em modo plano; o plano passa pelo modal.
            'mode' => ['nullable', 'in:direct,plan'],
            'agent' => ['nullable', 'in:claude,opencode'],
            // Modo plano com o projeto no meio de um turno: espera ou corta.
            'if_busy' => ['nullable', 'in:queue,interrupt'],
            // Resposta de outra tarefa, anexada inteira aqui (o assistente
            // não precisa copiar milhares de caracteres pela própria saída).
            'with_task_reply' => ['nullable', 'integer'],
        ]);

        if (isset($data['with_task_reply'])) {
            $source = AssistantTask::with('project')->find($data['with_task_reply']);

            if (! $source || trim((string) $source->reply) === '') {
                return response()->json(['message' => "A tarefa #{$data['with_task_reply']} não existe ou ainda não tem resposta."], 422);
            }

            $data['text'] .= "\n\nResposta da tarefa #{$source->id} (projeto {$source->project?->name}):\n{$source->reply}";
        }

        $agent = $data['agent'] ?? null;
        $plan = ($data['mode'] ?? null) === 'plan';
        if ($agent === 'opencode') {
            if (! $this->openCode->enabled()) {
                return response()->json(['message' => 'Ative o OpenCode com uma chave de API em Configurações.'], 409);
            }

            return $this->sendToOpenCode($this->tasks->create($project, $data['text'], $data['then'] ?? null), $plan);
        }

        // Pedido esperando o usuário (permissão/pergunta/plano): o texto cairia
        // em cima do prompt. A decisão é dele, no modal do Cockpit.
        if (Approval::query()->pending()->where('project_id', $project->id)->exists()) {
            return response()->json(['message' => "O {$project->name} está esperando uma decisão do usuário no Cockpit (permissão, pergunta ou plano). Avise o usuário; mande a instrução depois que ele responder."], 409);
        }

        if (Approvals::expiredWait($project)) {
            return response()->json(['message' => AssistantPowersController::expiredMessage($project)], 409);
        }

        // A conta em uso precisa ter cota antes de receber uma nova tarefa.
        $account = $project->claudeAccount();
        if ($account->isLimited()) {
            $until = $account->limited_until->setTimezone(config('app.timezone'))->format('H:i');

            return response()->json(['message' => "A conta {$account->name} do {$project->name} está no limite de uso até {$until}. Troque a conta com trocar_conta e mande de novo, ou espere."], 409);
        }

        $agentSession = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        $queued = $agentSession->status === AgentSession::STATUS_RUNNING;

        if ($plan) {
            return $this->instructPlan($project, $agentSession, $data);
        }

        $task = $this->tasks->create($project, $data['text'], $data['then'] ?? null);

        if (! $this->dispatcher->deliver($agentSession, $this->tasks->prompt($task))) {
            $task->delete();

            return response()->json(['message' => 'Não consegui abrir o terminal desse projeto (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['ok' => true, 'queued' => $queued, 'task' => $task->id, 'agent' => 'claude']);
    }

    public function instructOpenCodeForPath(Request $request): JsonResponse
    {
        $data = $request->validate(['path' => ['required', 'string']]);
        $project = Project::query()->userProjects()->where('path', $data['path'])->firstOrFail();
        $request->merge(['agent' => 'opencode']);

        return $this->instruct($request, $project);
    }

    private function sendToOpenCode(AssistantTask $task, bool $plan): JsonResponse
    {
        try {
            $message = $this->openCode->send($task, $plan);
        } catch (ConnectionException|RuntimeException $error) {
            $task->delete();
            $busy = $error->getCode() === 409;

            return response()->json([
                'message' => $busy ? $error->getMessage() : 'Não consegui enviar a tarefa ao OpenCode.',
            ], $busy ? 409 : 502);
        }

        CollectOpenCodeTask::dispatch($task->id, $message, now()->addHour()->timestamp)->delay(now()->addSeconds(5));

        return response()->json([
            'ok' => true,
            'task' => $task->id,
            'queued' => false,
            'agent' => 'opencode',
            'mode' => $plan ? 'plan' : 'direct',
        ]);
    }

    /**
     * Modo plano: precisa reabrir o terminal do projeto. Ocupado e sem
     * `if_busy`, devolve o que ele está fazendo pro assistente perguntar
     * ao usuário (interromper ou enfileirar) — não decide sozinho.
     *
     * @param  array{text: string, then?: ?string, if_busy?: ?string}  $data
     */
    private function instructPlan(Project $project, AgentSession $agentSession, array $data): JsonResponse
    {
        // Ocupado inclui a tarefa rodando em subagente: reabrir em modo plano a mataria.
        $busy = AssistantTurn::projectBusy($project, $agentSession);
        $ifBusy = $data['if_busy'] ?? null;

        if ($busy && $ifBusy === null) {
            $doing = $agentSession->summary ?: ($agentSession->activity ?: 'outro pedido');

            return response()->json([
                'busy' => true,
                'doing' => $doing,
                'message' => "O {$project->name} está no meio de: «{$doing}». Pra planejar, o terminal dele reabre em modo plano. "
                    .'Se o usuário já disse o que fazer, chame de novo com se_ocupado (interromper = corta agora; fila = começa quando ele terminar). '
                    .'Se não disse, pergunte: "interrompo ou coloco na fila?".',
            ], 409);
        }

        // Outro plano aberto no projeto: este entra na fila atrás dele. Dois em
        // "planning" juntos, a aprovação de um podia ser tomada pelo outro.
        $open = AssistantTask::query()->where('project_id', $project->id)->where('mode', AssistantTask::MODE_PLAN)
            ->whereIn('status', [AssistantTask::STATUS_PLANNING, AssistantTask::STATUS_APPROVED, AssistantTask::STATUS_EXECUTING])->exists();
        $wait = $open || ($busy && $ifBusy === 'queue');
        $task = $this->tasks->create($project, $data['text'], $data['then'] ?? null, AssistantTask::MODE_PLAN, AssistantTask::STATUS_QUEUED);

        if (! $wait && ! $this->tasks->startPlanning($task)) {
            $task->delete();

            return response()->json(['message' => 'Não consegui abrir o terminal desse projeto (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['ok' => true, 'queued' => $wait, 'mode' => 'plan', 'task' => $task->id]);
    }

    /** Tarefas abertas que o assistente mandou (`?project=` filtra), da mais antiga pra mais nova. */
    public function openTasks(Request $request): JsonResponse
    {
        $tasks = AssistantTask::query()
            ->whereIn('status', AssistantTasks::OPEN)
            ->when($request->query('project'), fn ($q, $project) => $q->where('project_id', (int) $project))
            ->with('project:id,name')
            ->oldest('id')
            ->get();

        return response()->json(['tasks' => $tasks->map(fn (AssistantTask $task) => [
            'id' => $task->id,
            'project' => $task->project?->name,
            'status' => $task->status,
            'mode' => $task->mode,
            'created_at' => $task->created_at,
            'instruction' => Str::limit($task->instruction, 197),
        ])->values()]);
    }

    /** Fecha as tarefas que o usuário mandou fechar (ver AssistantTasks::close). */
    public function closeTasks(Request $request): JsonResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']])['ids'];
        $found = AssistantTask::query()->with('project')->whereIn('id', $ids)->get()->keyBy('id');
        $result = ['closed' => [], 'already' => [], 'missing' => []];

        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            $task = $found->get($id);
            $result[$task === null ? 'missing' : ($this->tasks->close($task) ? 'closed' : 'already')][] = $id;
        }

        return response()->json($result);
    }

    /**
     * Uma tarefa e a resposta dela, em partes de AssistantTasks::PART
     * caracteres (`?offset=`): documentação longa não cabe numa saída só.
     */
    public function task(Request $request, AssistantTask $task): JsonResponse
    {
        $reply = (string) $task->reply;
        $total = mb_strlen($reply);
        $offset = max(0, (int) $request->query('offset', 0));
        $part = mb_substr($reply, $offset, AssistantTasks::PART);
        $next = $offset + mb_strlen($part);

        return response()->json([
            'id' => $task->id,
            'project' => $task->project?->name,
            'status' => $task->status,
            'instruction' => Str::limit($task->instruction, 2000),
            'next_step' => $task->next_step,
            'reply' => $part,
            'offset' => $offset,
            'total' => $total,
            'next_offset' => $next < $total ? $next : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Project $project): array
    {
        $session = $project->latestSession;

        return [
            'id' => $project->id,
            'name' => $project->name,
            'project' => $project->parent?->name ?? $project->name,
            'is_instance' => (bool) $project->is_worktree,
            'branch' => $project->branch,
            'status' => $session?->status ?? AgentSession::STATUS_IDLE,
            'last_prompt' => $session?->summary,
            'last_activity_at' => $session?->finished_at ?? $session?->started_at,
            // Tokens que cada turno relê (o gasto); a compactação segura em cockpit.context.
            'context_tokens' => $session?->context_tokens,
            'claude_account' => ($account = $project->claudeAccount())->name,
            // "5h: 72% · semana: 20%": perto do fim, a troca de conta vem aí.
            'claude_account_usage' => $account->usageLabel(),
            // No limite: instrução é recusada até trocar a conta (trocar_conta) ou o horário passar.
            'claude_account_limited_until' => $account->isLimited() ? $account->limited_until->toIso8601String() : null,
            // Tarefa ainda rodando em subagente: o status pode dizer "terminou" com o trabalho em andamento.
            'open_task' => AssistantTasks::openDirectTask($project)?->id,
            'github_account' => $project->githubAccount()?->external_user_id,
            // Pedidos esperando o usuário no modal (não dá pra teclar por cima).
            'pending_approvals' => Approval::query()->pending()->where('project_id', $project->id)->count(),
        ];
    }
}
