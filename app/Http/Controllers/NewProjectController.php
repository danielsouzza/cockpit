<?php

namespace App\Http\Controllers;

use App\Domain\Integrations\Services\GitHubClient;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Provisioning\RepoInspector;
use App\Domain\Projects\Provisioning\TemplateCatalog;
use App\Http\Requests\StoreProvisionRequest;
use App\Jobs\ProvisionProject;
use App\Models\Integration;
use App\Models\ProjectProvision;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * "Novo projeto": a partir de template (templates/) ou clonando do
 * GitHub. O trabalho pesado é o job ProvisionProject — aqui só
 * valida, cria a linha project_provisions e mostra o andamento.
 */
class NewProjectController extends Controller
{
    public function __construct(private GitHubClient $github) {}

    public function create(TemplateCatalog $templates): Response
    {
        return Inertia::render('Projects/New', [
            'templates' => $templates->all(),
            'projectsDir' => config('cockpit.projects_dir'),
            'githubConnected' => $this->github->connected(),
            // Filtro "Seus repositórios" por conta (só aparece com mais de uma).
            'githubAccounts' => Integration::query()->github()->get()->map(fn (Integration $a) => [
                'id' => $a->id,
                'login' => $a->external_user_id,
                'is_default' => $a->id === Integration::defaultGitHub()?->id,
            ])->values(),
            // Serviços pra ligar ao projeto (banco, redis, mail), por categoria.
            'services' => Service::orderBy('name')->get()->groupBy(fn (Service $s) => $s->category())
                ->map(fn ($group) => $group->map(fn (Service $s) => ['id' => $s->id, 'name' => $s->name, 'label' => $s->definition()['label'], 'version' => $s->version])->values()),
            'recent' => ProjectProvision::query()->latest()->limit(5)->get(['id', 'name', 'source', 'status', 'step', 'created_at', 'project_id']),
        ]);
    }

    public function store(StoreProvisionRequest $request): RedirectResponse
    {
        return redirect()->route('provisions.show', $this->enqueue($request));
    }

    public function storeForAssistant(StoreProvisionRequest $request): JsonResponse
    {
        if ($request->validated('source') === 'github'
            && ! preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', (string) $request->validated('repository'))) {
            return response()->json(['message' => 'Informe o repositório GitHub no formato owner/repo.'], 422);
        }

        $provision = $this->enqueue($request);

        return response()->json(['id' => $provision->id, 'status' => $provision->status, 'name' => $provision->name], 202);
    }

    private function enqueue(StoreProvisionRequest $request): ProjectProvision
    {
        $data = $request->validated();

        $provision = ProjectProvision::create([
            'source' => $data['source'],
            'template' => $data['source'] === 'template' ? $data['template'] : null,
            'repository' => $data['source'] === 'github' ? $data['repository'] : null,
            'branch' => $data['branch'] ?? null,
            'name' => $data['name'],
            'slug' => $request->slug(),
            'path' => $request->path(),
            'options' => [
                'database' => $data['database'] ?? 'none',
                'prompt' => $data['source'] === 'ai' ? $data['prompt'] : null,
                'services' => $data['source'] === 'ai' ? array_map('intval', $data['ai_services'] ?? []) : [],
                'redis' => $data['redis'] ?? null,
                'mail' => $data['mail'] ?? null,
                'migrate' => $request->boolean('migrate', true),
                // Clone que o Claude termina de configurar (ver SetupSession).
                'claude' => $data['source'] === 'github' && $request->boolean('claude'),
                // Projeto não-Laravel com compose (ver ComposeStack).
                'compose' => $data['source'] === 'github' && ($data['runtime'] ?? null) !== 'node' && ! empty($data['compose_file']) ? [
                    'file' => $data['compose_file'],
                    'web' => $data['web_service'],
                    'port' => (int) $data['web_port'],
                    'env' => $request->composeEnv(),
                ] : null,
                // Front/Node sem compose de dev (ver NodeStack).
                'node' => $request->nodePreset(),
                // Android nativo (ver AndroidStack): detectado de novo no clone.
                'android' => $data['source'] === 'github' && ($data['runtime'] ?? null) === AndroidStack::KEY,
                'github' => [
                    'create' => in_array($data['source'], ['template', 'ai'], true) && $request->boolean('github_create'),
                    'owner' => $data['github_owner'] ?? null,
                    'private' => $request->boolean('github_private', true),
                    // Conta escolhida no filtro de repos (null = a que enxerga o repo).
                    'account' => isset($data['github_account']) ? (int) $data['github_account'] : null,
                ],
            ],
        ]);

        ProvisionProject::dispatch($provision);

        return $provision;
    }

    public function show(ProjectProvision $provision): Response
    {
        return Inertia::render('Projects/Provision', [
            'provision' => $this->present($provision),
        ]);
    }

    /**
     * Poll da tela de andamento. `offset` = quanto do log o browser já
     * tem — volta só o resto.
     */
    public function status(Request $request, ProjectProvision $provision): JsonResponse
    {
        return response()->json($this->present($provision, (int) $request->query('offset', 0)));
    }

    /** ?account=<id>: só os repos daquela conta do GitHub; sem ele, de todas. */
    public function repositories(Request $request): JsonResponse
    {
        $account = $request->integer('account') ? Integration::query()->github()->find($request->integer('account')) : null;

        try {
            return response()->json(['repositories' => $this->github->using($account)->repositories($request->query('q'))]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function branches(Request $request): JsonResponse
    {
        $parsed = GitHubClient::parse((string) $request->query('repository'));

        if (! $parsed) {
            return response()->json(['branches' => []]);
        }

        try {
            return response()->json(['branches' => $this->github->branches("{$parsed[0]}/{$parsed[1]}")]);
        } catch (Throwable $e) {
            return response()->json(['branches' => [], 'message' => $e->getMessage()]);
        }
    }

    /**
     * Clone raso descartável do repo escolhido → o que o formulário
     * precisa mostrar (Laravel? compose, serviços, entrada, variáveis).
     */
    public function inspect(Request $request, RepoInspector $inspector): JsonResponse
    {
        $repository = (string) $request->query('repository');
        $branch = $request->query('branch') ?: null;

        if ($repository === '' || str_starts_with($repository, '-') || ($branch && str_starts_with($branch, '-'))) {
            return response()->json(['message' => 'Repositório inválido.'], 422);
        }

        set_time_limit(180);

        try {
            return response()->json($inspector->inspect($repository, $branch));
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function owners(): JsonResponse
    {
        try {
            return response()->json(['owners' => $this->github->owners()]);
        } catch (Throwable $e) {
            return response()->json(['owners' => [], 'message' => $e->getMessage()], 422);
        }
    }

    private function present(ProjectProvision $provision, int $offset = 0): array
    {
        $log = (string) $provision->log;

        return [
            'id' => $provision->id,
            'name' => $provision->name,
            'slug' => $provision->slug,
            'path' => $provision->path,
            'source' => $provision->source,
            'template' => $provision->template,
            'repository' => $provision->repository,
            'status' => $provision->status,
            'step' => $provision->step,
            'error' => $provision->error,
            'project_id' => $provision->project_id,
            'parent_id' => $provision->source === 'worktree' ? $provision->option('parent_id') : null,
            'claude' => $provision->source === 'ai' || (bool) $provision->option('claude'),
            'url' => "http://{$provision->slug}.localhost",
            'log' => substr($log, max(0, $offset)),
            'log_length' => strlen($log),
        ];
    }
}
