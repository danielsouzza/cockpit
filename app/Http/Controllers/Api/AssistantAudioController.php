<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Domain\Assistant\TranscribeAudio;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Nota de voz do canal WhatsApp (whatsapp/): transcrita (TranscribeAudio)
 * e entregue ao assistente como o chat digitado, com a marca de que veio
 * de voz. Devolve o texto ouvido: o bridge o põe no "Ouvi" da resposta.
 */
class AssistantAudioController extends Controller
{
    public function __invoke(Request $request, AssistantWorkspace $assistant, TranscribeAudio $transcriber): JsonResponse
    {
        if (! str_starts_with((string) $request->header('Content-Type'), 'audio/ogg')) {
            return response()->json(['message' => 'Só nota de voz (audio/ogg).'], 415);
        }

        $audio = $request->getContent();

        if ($audio === '') {
            return response()->json(['message' => 'Áudio vazio.'], 422);
        }

        if (strlen($audio) > TranscribeAudio::MAX_BYTES) {
            return response()->json(['message' => 'Áudio grande demais.'], 413);
        }

        try {
            $text = $transcriber->transcribe($audio);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        if ($text === '') {
            return response()->json(['message' => 'Não entendi o áudio.'], 422);
        }

        if (! $assistant->send(TurnOrigin::mark('whatsapp', audio: true).$text)) {
            return response()->json(['message' => 'Não consegui falar com o assistente (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['text' => $text]);
    }
}
