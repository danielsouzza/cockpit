<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\WhatsApp\WhatsAppBridge;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O assistente liga e desliga o WhatsApp quando o usuário pede (ferramenta
 * `whatsapp` do MCP projects): a conversa e/ou os avisos dos projetos.
 * Devolve o status, pro assistente confirmar o que ficou.
 */
class AssistantWhatsAppSwitchController extends Controller
{
    public function __invoke(Request $request, WhatsAppBridge $bridge): JsonResponse
    {
        $conversation = $request->input('conversation');
        $notices = $request->input('notices');

        if (($conversation === null && $notices === null)
            || ($conversation !== null && ! is_bool($conversation))
            || ($notices !== null && ! is_bool($notices))) {
            return response()->json(['message' => 'Mande conversation e/ou notices, true ou false.'], 422);
        }

        if ($conversation !== null && ! $bridge->command('conversation', ['active' => $conversation])) {
            return response()->json(['message' => 'WhatsApp fora do ar (container whatsapp).'], 502);
        }

        if ($notices !== null && ! $bridge->command('notices', ['on' => $notices])) {
            return response()->json(['message' => 'WhatsApp fora do ar (container whatsapp).'], 502);
        }

        return response()->json($bridge->status());
    }
}
