<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\WhatsApp\WhatsAppTurn;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Nota de voz do canal WhatsApp (whatsapp/): o agent-runner transcreve
 * pelo reconhecimento do Claude (agent-runner/src/transcribe.mjs) e o
 * texto entra no assistente como o chat digitado, com a marca de que veio
 * de voz. Devolve o texto ouvido: o bridge o põe no "Ouvi" da resposta.
 */
class AssistantAudioController extends Controller
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __invoke(Request $request, AssistantWorkspace $assistant): JsonResponse
    {
        if (! str_starts_with((string) $request->header('Content-Type'), 'audio/ogg')) {
            return response()->json(['message' => 'Só nota de voz (audio/ogg).'], 415);
        }

        $audio = $request->getContent();

        if ($audio === '') {
            return response()->json(['message' => 'Áudio vazio.'], 422);
        }

        if (strlen($audio) > self::MAX_BYTES) {
            return response()->json(['message' => 'Áudio grande demais.'], 413);
        }

        $session = $assistant->session();

        try {
            $response = Http::withToken((string) config('cockpit.hook_token'))
                ->withBody($audio, 'audio/ogg')
                ->acceptJson()
                ->timeout(200)
                ->post(config('cockpit.agent_runner_url')."/transcribe?session={$session->id}&language=pt");
        } catch (Throwable) {
            return response()->json(['message' => 'agent-runner fora do ar.'], 502);
        }

        if ($response->failed()) {
            return response()->json(['message' => $response->json('message')
                ?? "O agent-runner não transcreveu (HTTP {$response->status()}). Se ele é de uma versão antiga, reinicie: docker compose up -d --renew-anon-volumes agent-runner."], 502);
        }

        $text = trim((string) $response->json('text'));

        if ($text === '') {
            return response()->json(['message' => 'Não entendi o áudio.'], 422);
        }

        if (! $assistant->send(WhatsAppTurn::AUDIO.$text)) {
            return response()->json(['message' => 'Não consegui falar com o assistente (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['text' => $text]);
    }
}
