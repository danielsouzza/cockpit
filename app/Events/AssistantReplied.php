<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * O assistente terminou um turno com uma resposta. Evento comum (não
 * broadcast): é a porta pra canais de fora do navegador, como o
 * WhatsApp (app/Domain/Assistant/WhatsApp), ouvirem sem o ingest
 * conhecer nenhum deles.
 */
class AssistantReplied
{
    use Dispatchable;

    /**
     * $prompt: o que abriu o turno (o summary da sessão), pra quem ouve
     * saber de onde veio a pergunta (ver WhatsApp\WhatsAppTurn).
     */
    public function __construct(public readonly string $text, public readonly ?string $prompt = null) {}
}
