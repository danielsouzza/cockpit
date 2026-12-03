<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * O assistente terminou um turno com uma resposta. Evento comum (não
 * broadcast): é a porta pra canais de fora do navegador, como o
 * WhatsApp e o Telegram (app/Domain/Assistant/Channels), ouvirem sem
 * o ingest conhecer nenhum deles.
 */
class AssistantReplied
{
    use Dispatchable;

    /**
     * $prompt: o que abriu o turno (o summary da sessão), pra quem ouve
     * saber de onde veio a pergunta (ver Channels\TurnOrigin).
     */
    public function __construct(public readonly string $text, public readonly ?string $prompt = null) {}
}
