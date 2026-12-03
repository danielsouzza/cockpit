<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\WhatsApp\WhatsAppBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Painel do WhatsApp no dock do assistente (WhatsAppPanel.jsx): QR,
 * número conectado e o interruptor da conversa. Tudo repassado ao bridge.
 */
class AssistantWhatsAppController extends Controller
{
    public function __construct(private readonly WhatsAppBridge $bridge) {}

    public function status(): JsonResponse
    {
        return response()->json($this->bridge->status());
    }

    public function connect(): JsonResponse
    {
        return $this->send('connect');
    }

    public function logout(): JsonResponse
    {
        return $this->send('logout');
    }

    public function conversation(Request $request): JsonResponse
    {
        // fetch(): erro em JSON, não o redirect com erros das rotas web.
        if (! is_bool($request->input('active'))) {
            return response()->json(['message' => 'active deve ser true ou false.'], 422);
        }

        return $this->send('conversation', ['active' => $request->input('active')]);
    }

    public function notices(Request $request): JsonResponse
    {
        if (! is_bool($request->input('on'))) {
            return response()->json(['message' => 'on deve ser true ou false.'], 422);
        }

        return $this->send('notices', ['on' => $request->input('on')]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function send(string $command, array $body = []): JsonResponse
    {
        return $this->bridge->command($command, $body)
            ? response()->json(['ok' => true])
            : response()->json(['message' => 'WhatsApp fora do ar (container whatsapp).'], 502);
    }
}
