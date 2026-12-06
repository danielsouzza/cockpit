<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SwitchConversationService;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Integrations\Services\GitHubAccounts;
use App\Domain\Projects\Services\FrontService;
use App\Domain\Projects\Services\MonorepoService;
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
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * O que o orquestrador (MCP `projects`) faz sozinho num projeto, além de
 * mandar instrução: ver a tela do terminal e teclar (destravar menus e
 * telas), ver e mudar a sessão (modo, modelo, esforço), reiniciar o
 * terminal, containers, abrir PR, trocar contas, criar e encerrar frente,
 * fechar o chat e trocar de conversa.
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

        if (Approvals::expiredWait($project)) {
            return response()->json(['message' => self::expiredMessage($project)], 409);
        }

        $response = $this->runner()->post("/sessions/{$this->session($project)->id}/keys", ['keys' => $validator->validated()['keys']]);

        return $response->successful()
            ? response()->json(['ok' => true])
            : response()->json(['message' => $response->json('message', 'O terminal desse projeto está fechado — use reiniciar.')], $response->status() === 404 ? 409 : 502);
    }

    /** Modo, modelo, esforço, thinking e modo rápido da sessão (só modo chat). */
    public function settings(Project $project): JsonResponse
    {
        $response = rescue(fn () => $this->runner()->get("/sessions/{$this->session($project)->id}/settings"), null, false);

        return match (true) {
            $response === null => response()->json(['message' => 'agent-runner fora do ar.'], 502),
            $response->status() === 404 => response()->json(['message' => "O terminal do {$project->name} está fechado: mudar a sessão abre ele."], 409),
            default => response()->json($response->json(), $response->status()),
        };
    }

    /**
     * Muda o que vier; abre o terminal se estiver fechado. O agent-runner
     * valida (modos, modelos e esforços que a sessão aceita) e aplica tudo
     * ou nada.
     */
    public function configure(Request $request, Project $project): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'mode' => ['sometimes', 'string'],
            'model' => ['sometimes', 'string'],
            'effort' => ['sometimes', 'string'],
            'thinking' => ['sometimes', 'boolean'],
            'fast' => ['sometimes', 'boolean'],
        ])->validate();

        if ($data === []) {
            return response()->json(['message' => 'Diga o que mudar: mode, model, effort, thinking e/ou fast.'], 422);
        }

        $session = $this->session($project);

        if ($this->dispatcher->ensureSpawned($session, trustFolder: true) === null) {
            return response()->json(['message' => "Não consegui abrir o terminal do {$project->name}."], 502);
        }

        // Sessão recém-aberta: o chat lista modelos e modos depois do init.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $response = rescue(fn () => $this->runner()->post("/sessions/{$session->id}/settings", $data), null, false);

            if ($response === null || $response->status() !== 404) {
                break;
            }

            Sleep::for(500)->milliseconds();
        }

        return $response === null
            ? response()->json(['message' => 'agent-runner fora do ar.'], 502)
            : response()->json($response->json(), $response->status() === 404 ? 409 : $response->status());
    }

    /**
     * Reabre o terminal. Não por cima de um pedido do usuário; trabalhando
     * (turno ou tarefa em subagente, que morreria junto), só com `force`.
     * Planejando uma tarefa, volta em modo plano (senão o plano nunca vem).
     */
    public function restart(Request $request, Project $project): JsonResponse
    {
        $session = $this->session($project);

        if (Approval::query()->pending()->where('project_id', $project->id)->exists()) {
            return response()->json(['message' => "O {$project->name} está esperando uma decisão do usuário no Cockpit. Reiniciar descartaria o pedido; avise o usuário."], 409);
        }

        if (AssistantTurn::projectBusy($project, $session) && ! $request->boolean('force')) {
            return response()->json(['busy' => true, 'message' => "O {$project->name} está trabalhando: reiniciar corta o que ele faz (inclusive tarefa em subagente). Pergunte ao usuário; pra reiniciar mesmo assim, chame com forcar."], 409);
        }

        $planning = AssistantTask::query()->where('project_id', $project->id)->where('status', AssistantTask::STATUS_PLANNING)->exists();

        if ($this->dispatcher->ensureSpawned($session, restart: true, permissionMode: $planning ? 'plan' : null) === null) {
            return response()->json(['message' => 'Não consegui reabrir: o agent-runner não respondeu.'], 502);
        }

        return response()->json(['ok' => true]);
    }

    /** Frente nova do projeto, pelo mesmo serviço da tela. */
    public function createFront(Request $request, Project $project, FrontService $fronts, MonorepoService $monorepo): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        // Nome vira pasta e branch; base vira argumento do git (sem "-" no começo).
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9 _-]+$/'],
            'repos' => ['array'],
            'repos.*' => ['string'],
            'base' => ['nullable', 'string', 'max:255', 'not_regex:/^-/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Nome da frente: até 40 letras, números, espaço, _ ou -. Base: nome de branch.'], 422);
        }
        $data = $validator->validated();

        if (empty($data['repos']) && $monorepo->isMonorepo($project)) {
            return response()->json(['message' => 'Diga os repositórios da frente: '.implode(', ', $monorepo->sourceRepos($project)).'.'], 422);
        }

        try {
            $front = $fronts->create($project, $data['name'], array_values($data['repos'] ?? []), $data['base'] ?? null);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['id' => $front->id, 'name' => $front->name, 'branch' => $front->branch]);
    }

    /**
     * Encerra a frente (pasta, worktree, chat). Branch não mergeada: 409
     * com a mensagem do serviço, pro assistente perguntar e voltar com
     * `confirmed`.
     */
    public function destroyFront(Request $request, Project $project, FrontService $fronts): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        if (! $project->is_worktree) {
            return response()->json(['message' => "O {$project->name} não é uma frente: só frente se encerra."], 422);
        }

        if ($refused = $this->refuse($request, $project, $project->agentSessions()->latest('id')->first(), 'encerrar a frente')) {
            return $refused;
        }

        try {
            $fronts->destroy($project, $request->boolean('confirmed'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => "Frente {$project->name} encerrada."]);
    }

    /** Fecha o chat (o `claude`) do projeto sem reabrir. */
    public function stop(Request $request, Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);
        $session = $project->agentSessions()->latest('id')->first();

        if ($refused = $this->refuse($request, $project, $session, 'fechar o chat')) {
            return $refused;
        }

        $wasLive = $session ? $this->dispatcher->stop($session) : false;

        return match ($wasLive) {
            null => response()->json(['message' => 'O agent-runner não respondeu: o chat não foi fechado.'], 502),
            false => response()->json(['message' => "O chat do {$project->name} já estava fechado."]),
            true => response()->json(['message' => "Chat do {$project->name} fechado."]),
        };
    }

    /** As últimas conversas da pasta (8, título curto), com a atual marcada. */
    public function conversations(Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $list = $this->conversationList($project);
        if ($list === null) {
            return response()->json(['message' => 'O agent-runner não respondeu.'], 502);
        }

        $current = $project->agentSessions()->latest('id')->value('claude_session_id');

        return response()->json(['conversations' => array_map(fn (array $c) => [
            'id' => $c['id'],
            'title' => Str::limit((string) $c['title'], 59, '…'),
            'modified' => $c['modified'] ?? null,
            'current' => $c['id'] === $current,
        ], array_slice($list, 0, 8))]);
    }

    /**
     * Troca de conversa (id da lista, inteiro ou o começo) ou começa outra
     * ("nova"), pelo mesmo caminho da tela. Só id que a pasta tem: o modelo
     * não inventa um --resume.
     */
    public function switchConversation(Request $request, Project $project, SwitchConversationService $switcher): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $wanted = Str::lower(trim((string) $request->input('id')));
        $new = $wanted === 'nova';
        if (! $new && ! preg_match('/\A[0-9a-f]{8}[0-9a-f-]{0,28}\z/', $wanted)) {
            return response()->json(['message' => 'Diga o id da conversa (8+ caracteres, da lista) ou "nova".'], 422);
        }

        $session = $project->agentSessions()->latest('id')->first();
        if ($refused = $this->refuse($request, $project, $session, 'trocar de conversa')) {
            return $refused;
        }

        $target = null;
        if (! $new) {
            $list = $this->conversationList($project);
            if ($list === null) {
                return response()->json(['message' => 'O agent-runner não respondeu.'], 502);
            }

            $matches = array_values(array_filter($list, fn (array $c) => str_starts_with(Str::lower($c['id']), $wanted)));
            if (count($matches) !== 1) {
                return response()->json(['message' => $matches === []
                    ? "Conversa não encontrada no {$project->name}: veja a lista (chat conversas)."
                    : "Mais de uma conversa começa com {$wanted}: use mais caracteres do id."], 422);
            }
            $target = $matches[0];

            if ($target['id'] === $session?->claude_session_id) {
                return response()->json(['message' => "{$project->name} já está nessa conversa."]);
            }
        }

        if (! $switcher->switch($project, $target['id'] ?? null)) {
            return response()->json(['message' => 'O agent-runner não reabriu o chat: a conversa fica gravada pro próximo Iniciar.'], 502);
        }

        return response()->json(['message' => $target
            ? "{$project->name} agora na conversa \"".Str::limit((string) $target['title'], 59, '…').'".'
            : "{$project->name} numa conversa nova."]);
    }

    /** Conversas da pasta, pelo runner (lê os arquivos do Claude; não precisa do chat aberto). */
    private function conversationList(Project $project): ?array
    {
        $list = rescue(fn () => $this->runner()->get('/conversations', ['path' => $project->path, 'limit' => 60])->throw()->json('conversations'), null, false);

        return is_array($list) ? $list : null;
    }

    /**
     * As guardas do reiniciar, pra quem fecha ou troca o `claude`: não por
     * cima de um pedido do usuário; trabalhando, só com `force`.
     */
    private function refuse(Request $request, Project $project, ?AgentSession $session, string $action): ?JsonResponse
    {
        if (Approval::query()->pending()->where('project_id', $project->id)->exists()) {
            return response()->json(['message' => "O {$project->name} está esperando uma decisão do usuário no Cockpit. Não dá pra {$action} por cima; avise o usuário."], 409);
        }

        if (AssistantTurn::projectBusy($project, $session) && ! $request->boolean('force')) {
            return response()->json(['busy' => true, 'message' => "O {$project->name} está trabalhando: {$action} corta o que ele faz. Pergunte ao usuário; pra seguir mesmo assim, chame com forcar."], 409);
        }

        return null;
    }

    public static function expiredMessage(Project $project): string
    {
        return "O pedido do {$project->name} venceu sem resposta e o terminal dele está perguntando: quem responde é o usuário, no terminal. Avise o usuário; não tecle nem mande instrução por cima.";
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

        $uncommitted = $pullRequests->uncommitted($project);
        if ($uncommitted > 0) {
            return response()->json(['message' => "O {$project->name} tem {$uncommitted} arquivo(s) alterado(s) sem commit, que ficariam fora do PR. Peça pra ele commitar (send_instruction) e abra o PR depois."], 422);
        }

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

        $result = $accounts->assign($project, $account, (bool) $request->boolean('force'));

        return response()->json(['result' => $result, 'message' => self::assignMessage($project, $result, $account?->name ?? 'principal')]);
    }

    /** O que aconteceu, em frase (antes vinha só "busy", que o modelo lia como sucesso). */
    private static function assignMessage(Project $project, string $result, string $account): string
    {
        return match ($result) {
            'busy' => "Não troquei: o {$project->name} está trabalhando (turno ou tarefa em subagente) e trocar reinicia o terminal, cortando o trabalho. Pergunte ao usuário; pra trocar mesmo assim, chame com forcar.",
            'switched' => "Trocado pra {$account}: o terminal do {$project->name} reabriu nela, continuando a conversa.",
            default => "Gravado: o {$project->name} usa {$account} quando o terminal abrir.",
        };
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

        $result = $accounts->assign($project, $account, (bool) $request->boolean('force'));

        return response()->json(['result' => $result, 'message' => self::assignMessage($project, $result, $account?->external_user_id ?? 'padrão')]);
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
