<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\AzureSpeech;
use App\Domain\Assistant\ElevenLabsSpeech;
use App\Domain\Integrations\Services\GitHubAccounts;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Catálogo de integrações disponíveis — conectar é só credencial
 * (token). Qual lista/quadro alimenta qual projeto é escolhido DENTRO
 * de cada projeto (ProjectWorkBoardController), não aqui — um workspace
 * do ClickUp tem várias listas, cada projeto escolhe a(s) sua(s).
 */
class IntegrationController extends Controller
{
    private const AVAILABLE_DRIVERS = [
        'clickup' => 'ClickUp',
        'github' => 'GitHub',
        'elevenlabs' => 'ElevenLabs',
        'azure' => 'Azure Speech',
    ];

    public function __construct(
        private readonly GitHubAccounts $github,
        private readonly ElevenLabsSpeech $elevenLabs,
        private readonly AzureSpeech $azure,
    ) {}

    public function index(): Response
    {
        $connected = Integration::all()->keyBy('driver');

        return Inertia::render('Integrations', [
            'drivers' => collect(self::AVAILABLE_DRIVERS)->map(fn ($label, $driver) => [
                'driver' => $driver,
                'label' => $label,
                'connected' => $connected->has($driver),
                'integrationId' => $connected->get($driver)?->id,
                'name' => $connected->get($driver)?->name,
                'account' => $connected->get($driver)?->external_user_id,
            ])->values(),
            // GitHub aceita várias contas; projects_count = espaços fixados
            // nela (voltam pra padrão se ela for desconectada).
            'githubAccounts' => Integration::query()->github()->withCount('pinnedProjects')->get()->map(fn (Integration $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'login' => $a->external_user_id,
                'is_default' => $a->id === Integration::defaultGitHub()?->id,
                'projects_count' => $a->pinned_projects_count,
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'driver' => ['required', 'string', 'in:'.implode(',', array_keys(self::AVAILABLE_DRIVERS))],
            'name' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string'],
            // Azure: a chave vale por região (ex.: brazilsouth, eastus).
            'region' => ['required_if:driver,azure', 'nullable', 'string', 'max:40', 'regex:/^[a-z0-9]+$/'],
        ]);

        // GitHub: uma conta por login (pessoal, trabalho...) — valida o
        // token antes de gravar e mantém o editor na conta padrão.
        if ($data['driver'] === 'github') {
            try {
                $this->github->connect($data['name'], $data['token']);
            } catch (\InvalidArgumentException $e) {
                return back()->withErrors(['token' => "Token recusado: {$e->getMessage()}"]);
            } catch (\Throwable $e) {
                // Conta salva; falhou só o editor embutido (reiniciar o code-server).
                return back()->withErrors(['token' => $e->getMessage()]);
            }

            return back();
        }

        $integration = Integration::updateOrCreate(
            ['driver' => $data['driver']],
            ['name' => $data['name'], 'credentials' => $data['token']],
        );

        // Dobra como validação do token: se for inválido, você sabe
        // agora, não só quando o primeiro sync falhar. O id em si é
        // usado depois pra filtrar "só minhas tarefas".
        try {
            $userId = match ($integration->driver) {
                'elevenlabs' => $this->elevenLabs->currentUserId($data['token']),
                // Lista as vozes só pra validar chave + região; guarda a região.
                'azure' => tap($data['region'], fn () => $this->azure->voices($data['token'], $data['region'])),
                default => $integration->driver()->currentUserId(),
            };

            $integration->update(['external_user_id' => $userId]);
        } catch (\Throwable $e) {
            $integration->delete();

            return back()->withErrors(['token' => "Token recusado: {$e->getMessage()}"]);
        }

        return back();
    }

    public function destroy(Integration $integration): RedirectResponse
    {
        if ($integration->driver !== 'github') {
            $integration->delete();

            return back();
        }

        try {
            $this->github->disconnect($integration);
        } catch (\Throwable $e) {
            return back()->withErrors(['token' => $e->getMessage()]);
        }

        return back();
    }

    /** Conta do GitHub padrão: editor embutido e espaços sem conta fixa. */
    public function makeDefaultGitHub(Integration $integration): RedirectResponse
    {
        abort_unless($integration->driver === 'github', 404);

        try {
            $this->github->makeDefault($integration);
        } catch (\Throwable $e) {
            return back()->withErrors(['token' => $e->getMessage()]);
        }

        return back();
    }

    /**
     * Conta do GitHub do projeto (null = padrão). 409 + busy: o `claude`
     * está respondendo — a tela confirma e manda de novo com force.
     */
    public function assignGitHub(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['nullable', 'integer', 'exists:integrations,id'],
            'force' => ['boolean'],
        ]);

        $account = isset($data['account_id']) ? Integration::query()->github()->findOrFail($data['account_id']) : null;
        $result = $this->github->assign($project, $account, (bool) ($data['force'] ?? false));

        return response()->json(['result' => $result], $result === 'busy' ? 409 : 200);
    }

    /**
     * Listas reais do ClickUp (nome, não id) pra popular o dropdown do
     * "Vincular lista" — buscado via fetch() do formulário, JSON puro,
     * não uma página Inertia.
     */
    public function lists(Integration $integration): JsonResponse
    {
        try {
            return response()->json(['lists' => $integration->driver()->listAvailableLists()]);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }
}
