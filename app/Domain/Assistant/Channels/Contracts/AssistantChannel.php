<?php

namespace App\Domain\Assistant\Channels\Contracts;

/**
 * Um canal de fora do navegador por onde se conversa com o assistente
 * (WhatsApp, Telegram). Quem repassa a resposta (ForwardReplyToChannels)
 * e quem liga/desliga (a ferramenta `canal` do MCP) só conversam com isto.
 * Um canal novo é implementar esta interface e registrar no ChannelRegistry.
 */
interface AssistantChannel
{
    /** Chave estável: a mesma da marca do turno (TurnOrigin) e da rota. */
    public function key(): string;

    /** Nome pra gente: "WhatsApp", "Telegram". */
    public function label(): string;

    /**
     * Resposta do assistente. $kind: 'reply' (a pergunta veio deste canal)
     * ou 'notice' (aviso de projeto). O canal descarta o que os interruptores
     * dele não deixam passar.
     */
    public function deliver(string $text, string $kind): void;

    /**
     * Liga/desliga a conversa e/ou os avisos. null = não mexe.
     *
     * @return bool false = canal fora do ar ou não configurado
     */
    public function toggle(?bool $conversation, ?bool $notices): bool;

    /**
     * Resumo pro assistente confirmar o que ficou.
     *
     * @return array{connected: bool, conversation: bool, notices: bool}
     */
    public function summary(): array;
}
