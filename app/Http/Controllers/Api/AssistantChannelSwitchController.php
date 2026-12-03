<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\Channels\ChannelRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * O assistente liga e desliga um canal (WhatsApp, Telegram) quando o
 * usuário pede (ferramenta `canal` do MCP projects): a conversa e/ou os
 * avisos dos projetos. Devolve o que ficou, pro assistente confirmar.
 */
class AssistantChannelSwitchController extends Controller
{
    public function __invoke(Request $request, ChannelRegistry $channels, string $channel): JsonResponse
    {
        $target = $channels->get($channel);

        if ($target === null) {
            return response()->json(['message' => 'Canal desconhecido. Use: '.implode(', ', array_keys($channels->all())).'.'], 404);
        }

        $conversation = $request->input('conversation');
        $notices = $request->input('notices');

        if (($conversation === null && $notices === null)
            || ($conversation !== null && ! is_bool($conversation))
            || ($notices !== null && ! is_bool($notices))) {
            return response()->json(['message' => 'Mande conversation e/ou notices, true ou false.'], 422);
        }

        if (! $target->toggle($conversation, $notices)) {
            return response()->json(['message' => "{$target->label()} fora do ar ou não conectado: conecte em Configurações."], 502);
        }

        return response()->json(['channel' => $target->key(), 'label' => $target->label(), ...$target->summary()]);
    }
}
