<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\WhatsApp\WhatsAppBridge;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O assistente procura contatos e manda mensagem pra outra pessoa, quando o
 * usuário pede (ferramentas whatsapp_contatos e whatsapp_enviar do MCP
 * projects). Quem envia, com a digitação antes, é o bridge (whatsapp/).
 */
class AssistantWhatsAppContactsController extends Controller
{
    public function __construct(private readonly WhatsAppBridge $bridge) {}

    public function index(Request $request): JsonResponse
    {
        $contacts = $this->bridge->contacts((string) $request->query('q', ''));

        return $contacts === null
            ? response()->json(['message' => 'WhatsApp fora do ar (container whatsapp).'], 502)
            : response()->json(['contacts' => $contacts]);
    }

    public function send(Request $request): JsonResponse
    {
        $to = $request->input('to');
        $text = $request->input('text');

        if (! AssistantTurn::fromUser()) {
            return response()->json(['message' => AssistantTurn::REFUSAL], 403);
        }

        // Vazio já chega como null (ConvertEmptyStringsToNull).
        if (! is_string($to) || ! is_string($text)) {
            return response()->json(['message' => 'Diga pra quem (to) e o texto (text).'], 422);
        }

        $result = $this->bridge->send($to, $text);

        if ($result === null) {
            return response()->json(['message' => 'WhatsApp fora do ar (container whatsapp).'], 502);
        }

        return ($result['sent'] ?? false) === true
            ? response()->json($result)
            : response()->json(['message' => $result['error'] ?? 'Não consegui enviar.'], 422);
    }
}
