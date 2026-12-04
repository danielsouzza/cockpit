<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Integrations\Services\GitHubAccounts;
use App\Domain\Projects\Services\PullRequestService;
use App\Domain\Projects\Setup\SetupTools;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

/**
 * O que o orquestrador (MCP `projects`) faz sozinho num projeto, além de
 * mandar instrução: ver a tela do terminal e teclar (destravar menus e
 * telas), reiniciar o terminal, containers, abrir PR e trocar contas.
 * Mesmo token dos hooks. A regra que fica com o usuário: pedido de
 * permissão/pergunta/plano pendente (Approvals) se responde no modal —
 * com um desses aberto, teclar é recusado.
 */
class AssistantPowersController extends Controller
{
    private const KEYS = ['enter', 'esc', 'up', 'down', 'left', 'right', 'tab', 'shift-tab', 'ctrl-c', 'backspace', 'space', 'y', 'n', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    /** Modos que o assistente pode pôr (bypassPermissions fica com o usuário). */
    private const MODES = ['default', 'acceptEdits', 'plan', 'auto'];

    public function __construct(private readonly DispatchSessionService $dispatcher) {}

    public function screen(Project $project): JsonResponse
    {
        $session = $this->session($project);
        $screen = rescue(fn () => $this->runner()->get("/sessions/{$session->id}/screen")->throw()->json(), ['live' => false, 'screen' => ''], false);

        return response()->json([
            'live' => (bool) ($screen['live'] ?? false),
            'screen' => (string) ($screen['screen'] ?? ''),
            'status' => $session->status,
            'mode' => $screen['mode'] ?? null,
            'pending_approvals' => Approval::query()->pending()->where('project_id', $project->id)->get()->map(fn ($a) => Approvals::present($a))->values(),
        ]);
    }

    public function keys(Request $request, Project $project): JsonResponse
    {
        $validator = Validator::make($request->all(), ['keys' => ['required', 'array', 'min:1', 'max:30'], 'keys.*' => ['string', 'in:'.implode(',', self::KEYS)]]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Teclas válidas: '.implode(', ', self::KEYS)], 422);
        }

        if (Approval::query()->pending()->where('project_id', $project->id)->exists()) {
            return response()->json(['message' => "O {$project->name} está esperando uma decisão do usuário no Cockpit. Essa resposta é dele, no modal — não tecle por cima; avise o usuário."], 409);
        }

        $response = $this->runner()->post("/sessions/{$this->session($project)->id}/keys", ['keys' => $validator->validated()['keys']]);

        return $response->successful()
            ? response()->json(['ok' => true])
            : response()->json(['message' => $response->json('message', 'O terminal desse projeto está fechado — use reiniciar.')], $response->status() === 404 ? 409 : 502);
    }

    public function restart(Project $project): JsonResponse
    {
        $this->dispatcher->spawn($this->session($project), restart: true);

        return response()->json(['ok' => true]);
    }

    /** Modo em vigor: o do processo aberto; fechado, o guardado (com que ele reabre). */
    public function mode(Project $project): JsonResponse
    {
        $session = $this->session($project);
        $live = rescue(fn () => $this->runner()->get("/sessions/{$session->id}/screen")->throw()->json('mode'), null, false);

        return response()->json(['mode' => $live ?? $session->permission_mode ?? 'default', 'live' => $live !== null]);
    }

    /**
     * Troca o modo. Chat: na hora, pelo runner. Terminal: reabre o `claude`
     * naquele modo (--resume) — no meio de uma resposta, só com force.
     */
    public function setMode(Request $request, Project $project): JsonResponse
    {
        $validator = Validator::make($request->all(), ['mode' => ['required', 'string', 'in:'.implode(',', self::MODES)], 'force' => ['boolean']]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Modos: '.implode(', ', self::MODES).'.'], 422);
        }
        $mode = $validator->validated()['mode'];

        if (Approval::query()->pending()->where('project_id', $project->id)->exists()) {
            return response()->json(['message' => "O {$project->name} está esperando uma decisão do usuário no Cockpit. Troque o modo depois que ele responder."], 409);
        }

        $session = $this->session($project);
        $response = rescue(fn () => $this->runner()->post("/sessions/{$session->id}/mode", ['mode' => $mode]), null, false);

        if ($response?->successful()) {
            $applied = (string) $response->json('mode', $mode);
            $session->update(['permission_mode' => $applied]);

            return response()->json(['mode' => $applied, 'restarted' => false]);
        }

        if ($response?->status() !== 409) {
            return response()->json(['message' => $response?->json('message') ?? 'O agent-runner não respondeu: o modo não foi trocado.'], 502);
        }

        // Trabalhando: turno, menu esperando o usuário, ou tarefa direta
        // rodando num subagente (o turno principal já terminou). Reabrir corta.
        $working = in_array($session->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true)
            || AssistantTask::query()->where('project_id', $project->id)->where('status', AssistantTask::STATUS_PENDING)->exists();

        if ($working && ! $request->boolean('force')) {
            return response()->json(['message' => "O {$project->name} está trabalhando (resposta, menu ou tarefa em subagente), num terminal: trocar o modo reabre ele e corta o trabalho. Peça de novo com forcar, ou espere terminar."], 409);
        }

        if ($this->dispatcher->ensureSpawned($session, restart: true, permissionMode: $mode) === null) {
            return response()->json(['message' => 'O agent-runner não reabriu o terminal: o modo não foi trocado.'], 502);
        }

        // Escolha do usuário (não de uma tarefa): o reiniciar volta nele.
        $session->update(['permission_mode' => $mode]);

        return response()->json(['mode' => $mode, 'restarted' => true]);
    }

    public function containers(Project $project, string $action, SetupTools $tools): JsonResponse
    {
        abort_unless(in_array($action, ['up', 'stop', 'recreate'], true), 404);

        try {
            return response()->json($tools->{$action}($project));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function logs(Request $request, Project $project, SetupTools $tools): JsonResponse
    {
        try {
            return response()->json(['logs' => $tools->logs($project, $request->query('service'), min(500, max(10, (int) $request->query('tail', 100))))]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function pullRequest(Request $request, Project $project, PullRequestService $pullRequests): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:250'],
            'body' => ['nullable', 'string', 'max:60000'],
            'base' => ['nullable', 'string', 'max:250'],
            'draft' => ['boolean'],
        ]);

        try {
            $base = $data['base'] ?? $pullRequests->context($project)['defaultBase'];

            return response()->json($pullRequests->create($project, $data['title'], $data['body'] ?? null, $base, [], (bool) ($data['draft'] ?? false)));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** Conta do Claude do projeto, pelo nome ou slug ("principal" = segue a principal). */
    public function claudeAccount(Request $request, Project $project, ClaudeAccounts $accounts): JsonResponse
    {
        $wanted = (string) $request->input('account', '');
        $account = $this->isPrimary($wanted) ? null : ClaudeAccount::all()->first(fn ($a) => $this->same($a->name, $wanted) || $this->same($a->slug, $wanted));

        if (! $account && ! $this->isPrimary($wanted)) {
            return response()->json(['message' => 'Conta do Claude não encontrada. Contas: '.ClaudeAccount::pluck('name')->implode(', ')], 422);
        }

        return response()->json(['result' => $accounts->assign($project, $account, (bool) $request->boolean('force'))]);
    }

    /** Conta do GitHub do projeto, pelo login ou nome ("padrão" = segue a padrão). */
    public function githubAccount(Request $request, Project $project, GitHubAccounts $accounts): JsonResponse
    {
        $wanted = (string) $request->input('account', '');
        $all = Integration::query()->github()->get();
        $account = $this->isPrimary($wanted) ? null : $all->first(fn ($a) => $this->same((string) $a->external_user_id, $wanted) || $this->same($a->name, $wanted));

        if (! $account && ! $this->isPrimary($wanted)) {
            return response()->json(['message' => 'Conta do GitHub não encontrada. Contas: '.$all->pluck('external_user_id')->implode(', ')], 422);
        }

        return response()->json(['result' => $accounts->assign($project, $account, (bool) $request->boolean('force'))]);
    }

    private function session(Project $project): AgentSession
    {
        abort_if($project->isAssistant(), 404);

        return $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    }

    private function isPrimary(string $wanted): bool
    {
        return in_array(Str::of($wanted)->ascii()->lower()->trim()->toString(), ['', 'principal', 'padrao', 'default'], true);
    }

    private function same(string $a, string $b): bool
    {
        $norm = fn ($s) => Str::of($s)->ascii()->lower()->trim()->toString();

        return $norm($a) === $norm($b);
    }

    private function runner(): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))->baseUrl(config('cockpit.agent_runner_url'))->connectTimeout(2)->timeout(15);
    }
}
