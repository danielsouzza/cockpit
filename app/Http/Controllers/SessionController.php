<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Projects\Android\AndroidDeviceProfile;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Events\AgentSessionUpdated;
use App\Http\Requests\StoreSessionRequest;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * One physical folder (a project, or a git-worktree instance of one) has
 * exactly one terminal, in one conversation at a time. `agent_sessions` is
 * just this folder's most recent terminal; switching conversations
 * (conversation()) reuses that row — see app/Domain/Agents/README.md.
 */
class SessionController extends Controller
{
    public function __construct(
        private readonly DispatchSessionService $dispatcher,
        private readonly ProjectDockerService $docker,
        private readonly WorktreeInstanceService $worktrees,
        private readonly MonorepoService $monorepo,
    ) {}

    /**
     * O Claude de um projeto quis usar o preview com ele fechado: o
     * agent-runner manda a página do Cockpit pra cá, com o preview aberto.
     */
    public function openByPath(Request $request): RedirectResponse
    {
        $project = Project::query()->userProjects()->where('path', (string) $request->query('path'))->firstOrFail();

        return redirect()->route('projects.show', ['project' => $project, 'preview' => 1]);
    }

    public function show(Project $project): Response
    {
        $agentSession = $this->markSeen($project);

        $monorepo = $this->monorepo->isMonorepo($project);

        return Inertia::render('Projects/Terminal', [
            'project' => fn () => [
                'id' => $project->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'preview_host' => $project->previewHost(),
                // `android` → preview é a tela do emulador (AndroidPreview).
                'stack' => $project->stack,
                // Aparelho do emulador e os prontos pra trocar (AndroidPreview).
                'android_device' => $project->isAndroid() ? AndroidDeviceProfile::for($project) : null,
                'android_apis' => $project->isAndroid() ? AndroidDeviceProfile::apiLevels() : null,
                'android_suggested_api' => $project->isAndroid() ? AndroidDeviceProfile::suggestedApi(AndroidStack::detect($project->path)) : null,
                'path' => $project->path,
                // Monorepo: a raiz não é repositório (git subiria pra pasta de cima).
                'branch' => $monorepo ? null : ($this->worktrees->currentBranch($project) ?? $project->branch),
                'is_worktree' => $project->is_worktree,
                'monorepo' => $monorepo,
            ],
            // Repositórios de dentro do espaço monorepo, com branch e alterações.
            'repos' => fn () => $monorepo ? $this->monorepo->repos($project) : [],
            // Closures: reload parcial (`only: [...]`) só roda o que pediu —
            // cada uma dessas chama docker/git.
            'dockerRunning' => fn () => $this->docker->isRunning($project),
            // Abas do topo: projeto principal + todas as instâncias dele,
            // iguais vistas de qualquer uma delas (instância não tem
            // sub-instância, então a família é sempre raiz + filhos).
            'tabs' => fn () => $this->tabs($project->is_worktree && $project->parent ? $project->parent : $project),
            // Feeds both the "Nova instância" dialog and the header's
            // branch switcher (instances have the latter too).
            'baseBranches' => fn () => $monorepo ? null : $this->worktrees->baseBranches($project),
            // "Nova frente" no monorepo: os repositórios que podem ir pra ela,
            // sempre os da raiz (na página de uma frente também). null = espaço comum.
            'frontRepos' => function () use ($project) {
                $root = $project->is_worktree && $project->parent ? $project->parent : $project;

                return $this->monorepo->isMonorepo($root) ? $this->monorepo->sourceRepos($root) : null;
            },
            'permissionModes' => AgentSession::PERMISSION_MODES,
            // Conta do Claude: lista curta (sem consultar login) + a do projeto.
            'claudeAccounts' => fn () => ClaudeAccount::query()->orderByDesc('is_primary')->orderBy('name')->get(['id', 'name', 'is_primary']),
            'claudeAccount' => fn () => [
                'fixed_id' => $project->claude_account_id,
                'effective_id' => $project->claudeAccount()->id,
                'session_id' => $project->agentSessions()->latest('id')->value('claude_account_id'),
                'inherited' => $project->claude_account_id === null && $project->parent?->claude_account_id !== null,
            ],
            // Conta do GitHub (GH_TOKEN e git https do `claude`, PR pela tela).
            'githubAccounts' => fn () => Integration::query()->github()->get()->map(fn (Integration $a) => [
                'id' => $a->id,
                'name' => '@'.$a->external_user_id,
                'is_primary' => $a->id === Integration::defaultGitHub()?->id,
            ])->values(),
            'githubAccount' => fn () => [
                'fixed_id' => $project->github_integration_id,
                'effective_id' => $project->githubAccount()?->id,
                // Instância sem conta própria usando a do projeto principal.
                'inherited' => $project->github_integration_id === null && $project->parent?->github_integration_id !== null,
            ],
            'agentRunnerWsUrl' => config('cockpit.agent_runner_ws_url'),
            'hookToken' => config('cockpit.hook_token'),
            'codeServerUrl' => config('cockpit.code_server_url'),
            'agentSession' => $agentSession ? [
                'id' => $agentSession->id,
                'status' => $agentSession->status,
                'files_changed' => $agentSession->files_changed ?? [],
            ] : null,
            'integrations' => fn () => Integration::boards()->get(['id', 'name', 'driver']),
            'workBoards' => fn () => $project->workBoards()->with(['workItems', 'integration'])->get()->map(fn ($board) => [
                'id' => $board->id,
                'name' => $board->name,
                'externalListId' => $board->external_list_id,
                'lastSyncedAt' => $board->last_synced_at,
                'myUserId' => $board->integration->external_user_id,
                'workItems' => $board->workItems->map(fn ($item) => [
                    'id' => $item->id,
                    'title' => $item->title,
                    'description' => $item->description,
                    'externalStatus' => $item->external_status,
                    'assigneeIds' => $item->assignee_ids ?? [],
                    'started' => $item->started,
                ]),
            ]),
        ]);
    }

    /**
     * @return array{rootId: int, items: array<int, array<string, mixed>>}
     */
    private function tabs(Project $root): array
    {
        $tab = fn (Project $p, string $label) => [
            'id' => $p->id,
            'label' => $label,
            'branch' => $p->branch,
            'is_worktree' => (bool) $p->is_worktree,
            'status' => $p->latestSession?->status ?? 'idle',
        ];

        return [
            'rootId' => $root->id,
            'items' => [
                $tab($root, $root->name),
                // name é "{principal} — {nome}" — basta o nome. Corta no
                // " — " (não no nome atual da principal: renomear a
                // principal não muda o nome gravado nas frentes).
                ...$root->instances()->with('latestSession')->orderBy('id')->get()
                    ->map(fn (Project $i) => $tab($i, str_contains($i->name, ' — ') ? Str::afterLast($i->name, ' — ') : $i->name))
                    ->all(),
            ],
        ];
    }

    /**
     * Polled by the terminal page — the branch changes under it whenever
     * you `git checkout` in the terminal itself.
     */
    public function branch(Project $project): JsonResponse
    {
        return response()->json(['branch' => $this->worktrees->currentBranch($project)]);
    }

    public function switchBranch(Request $request, Project $project): RedirectResponse
    {
        // Ends up as a git argument — no leading "-".
        $validated = $request->validate(['branch' => ['required', 'string', 'max:255', 'not_regex:/^-/']]);

        try {
            $this->worktrees->switchBranch($project, $validated['branch']);
        } catch (RuntimeException $e) {
            return back()->withErrors(['branch' => $e->getMessage()]);
        }

        return back();
    }

    /**
     * "Iniciar terminal" (nunca rodou) ou "Reconectar" (processo morreu).
     * Reaproveita a mesma linha `agent_sessions` — respawna nela, o
     * `agent-runner` decide `--resume` sozinho a partir do
     * `claude_session_id` já salvo.
     */
    /** Terminou com você olhando: já foi visto, volta pra ocioso. */
    public function seen(Project $project): JsonResponse
    {
        $this->markSeen($project);

        return response()->json(['ok' => true]);
    }

    /**
     * "Aguardando revisão" = terminou e você ainda não viu. Abrir o
     * espaço conta como ver.
     */
    private function markSeen(Project $project): ?AgentSession
    {
        $session = $project->agentSessions()->latest('id')->first();

        if ($session?->status === AgentSession::STATUS_AWAITING_REVIEW) {
            $session->update(['status' => AgentSession::STATUS_IDLE]);
            AgentSessionUpdated::broadcastFor($session->setRelation('project', $project));
        }

        return $session;
    }

    public function start(StoreSessionRequest $request, Project $project): RedirectResponse
    {
        $agentSession = $project->agentSessions()->latest('id')->first();

        if (! $agentSession) {
            $agentSession = $project->agentSessions()->create([
                'status' => AgentSession::STATUS_IDLE,
                'permission_mode' => $request->validated('permission_mode'),
            ]);
        }

        $this->dispatcher->spawn($agentSession);

        return back();
    }

    /**
     * Voltar numa conversa anterior da pasta ou começar uma nova (null).
     * Grava na linha antes de reabrir: o hook só traz o id no primeiro
     * prompt, e qualquer reabertura antes disso (troca de conta, plano
     * aprovado, "Iniciar") voltaria pra conversa antiga. O restart é o da
     * troca de conta: o chat aberto continua conectado.
     */
    public function conversation(Request $request, Project $project): JsonResponse
    {
        // Vira --resume e nome de arquivo no runner: só uuid, sem sobra.
        // O campo tem que vir: ausente não é "nova".
        $validator = Validator::make($request->all(), [
            'claude_session_id' => ['present', 'nullable', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i'],
        ], ['claude_session_id' => 'Conversa inválida.']);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $agentSession = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        // Tamanho e última resposta eram da conversa anterior.
        $agentSession->update([
            'claude_session_id' => $validator->validated()['claude_session_id'],
            'context_tokens' => null,
            'last_message' => null,
        ]);

        if ($this->dispatcher->ensureSpawned($agentSession, restart: true) === null) {
            return response()->json(['message' => 'Não foi possível abrir a conversa agora.'], 409);
        }

        return response()->json(['ok' => true]);
    }
}
