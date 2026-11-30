<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\AzureSpeech;
use App\Domain\Assistant\ElevenLabsSpeech;
use App\Domain\Integrations\Services\GitHubEditorAuthService;
use App\Models\Integration;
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
        private readonly GitHubEditorAuthService $github,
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

        $integration = Integration::updateOrCreate(
            ['driver' => $data['driver']],
            ['name' => $data['name'], 'credentials' => $data['token']],
        );

        // Dobra como validação do token: se for inválido, você sabe
        // agora, não só quando o primeiro sync falhar. O id em si é
        // usado depois pra filtrar "só minhas tarefas" (ou, no GitHub,
        // só mostra com qual conta o editor tá logado).
        try {
            $userId = match ($integration->driver) {
                'github' => $this->github->login($data['token']),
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

        if ($integration->driver === 'github') {
            try {
                $this->github->syncToEditor($data['token']);
            } catch (\Throwable $e) {
                return back()->withErrors(['token' => $e->getMessage()]);
            }
        }

        return back();
    }

    public function destroy(Integration $integration): RedirectResponse
    {
        $integration->delete();

        if ($integration->driver === 'github') {
            try {
                $this->github->syncToEditor(null);
            } catch (\Throwable $e) {
                return back()->withErrors(['token' => $e->getMessage()]);
            }
        }

        return back();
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
