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

    public function __construct(public readonly string $text) {}
}
