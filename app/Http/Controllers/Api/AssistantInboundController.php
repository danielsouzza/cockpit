<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Texto do canal WhatsApp (whatsapp/): entra no assistente como o chat
 * digitado, com a marca de que veio de lá (é ela que manda a resposta de
 * volta pro WhatsApp, ver TurnOrigin).
 */
class AssistantInboundController extends Controller
{
    public function __invoke(Request $request, AssistantWorkspace $assistant): JsonResponse
    {
        // TrimStrings já tirou os espaços; vazio chega como null.
        $text = is_string($request->input('text')) ? mb_substr($request->input('text'), 0, 5000) : '';

        if ($text === '') {
            return response()->json(['message' => 'Texto vazio.'], 422);
        }

        if (! $assistant->send(TurnOrigin::mark('whatsapp').$text)) {
            return response()->json(['message' => 'Não consegui falar com o assistente (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['ok' => true]);
    }
}
