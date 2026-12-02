<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\VoiceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Browser side of the voice assistant (resources/js/assistant): boot its
 * terminal, hand it what the user said, and turn its replies into audio.
 */
class VoiceAssistantController extends Controller
{
    public function __construct(
        private readonly AssistantWorkspace $assistant,
        private readonly DispatchSessionService $dispatcher,
    ) {}

    /**
     * Makes sure the assistant's terminal is running; returns where the
     * dock connects to watch it.
     */
    public function start(): JsonResponse
    {
        try {
            $session = $this->assistant->session();
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        // Folder Cockpit itself created — no reason to ask about trusting it.
        $status = $this->dispatcher->ensureSpawned($session, trustFolder: true);

        if ($status === null) {
            return response()->json(['message' => 'agent-runner fora do ar — não deu pra abrir o assistente.'], 502);
        }

        return response()->json([
            'agent_session_id' => $session->id,
            'ws_url' => config('cockpit.agent_runner_ws_url')."/ws/sessions/{$session->id}?token=".config('cockpit.hook_token'),
            'spawned' => $status === 'spawned',
            'native_voice' => $this->nativeVoice(),
            // Ditado pelo reconhecimento do Claude (agent-runner dictate.mjs):
            // microfone do navegador, texto parcial ao vivo.
            'dictate_url' => config('cockpit.agent_runner_ws_url')."/ws/dictate/{$session->id}?token=".config('cockpit.hook_token'),
        ]);
    }

    /**
     * Ctrl+Espaço usa o ditado do próprio `claude` quando o agent-runner
     * tem microfone; senão, o reconhecimento do navegador.
     */
    private function nativeVoice(): bool
    {
        try {
            return (bool) Http::withToken(config('cockpit.hook_token'))
                ->timeout(3)
                ->get(config('cockpit.agent_runner_url').'/voice/status')
                ->json('native');
        } catch (Throwable) {
            return false;
        }
    }

    public function message(Request $request): JsonResponse
    {
        $text = $this->text($request, 5000);

        if ($text === null) {
            return response()->json(['message' => 'Texto vazio.'], 422);
        }

        if (! $this->assistant->send($text)) {
            return response()->json(['message' => 'Não consegui falar com o assistente (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * MP3 do provedor escolhido em Configurações; 204 = o navegador fala.
     * `provider`/`voice` opcionais: "Ouvir" da tela de configurações antes
     * de salvar.
     */
    public function speech(Request $request, VoiceSettings $voice): Response|JsonResponse
    {
        $text = $this->text($request, 2000);

        if ($text === null) {
            return response()->json(['message' => 'Texto vazio.'], 422);
        }

        $provider = in_array($request->input('provider'), VoiceSettings::PROVIDERS, true) ? $request->input('provider') : null;
        $voiceId = is_string($request->input('voice')) ? mb_substr($request->input('voice'), 0, 120) : null;

        try {
            $audio = $voice->synthesize($text, $provider, $voiceId);
        } catch (Throwable $e) {
            Log::warning('Voice synthesis failed, falling back to browser voice.', ['error' => $e->getMessage()]);

            return response()->noContent();
        }

        if ($audio === null) {
            return response()->noContent();
        }

        return response($audio, 200, ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'no-store']);
    }

    /**
     * Called with fetch(), so a bad request answers JSON instead of the
     * web routes' redirect-back-with-errors.
     */
    private function text(Request $request, int $max): ?string
    {
        $text = $request->input('text');

        return is_string($text) && trim($text) !== '' ? mb_substr(trim($text), 0, $max) : null;
    }
}
