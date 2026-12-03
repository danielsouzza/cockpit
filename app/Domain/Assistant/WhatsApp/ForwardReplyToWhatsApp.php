<?php

namespace App\Domain\Assistant\WhatsApp;

use App\Events\AssistantReplied;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Resposta do assistente → WhatsApp, só a do que veio de lá e a dos avisos
 * dos projetos (WhatsAppTurn). Em fila: o hook que trouxe a resposta
 * precisa responder rápido, e o bridge pode estar fora do ar.
 */
class ForwardReplyToWhatsApp implements ShouldQueue
{
    public int $tries = 1;

    public function __construct(private readonly WhatsAppBridge $bridge) {}

    public function handle(AssistantReplied $event): void
    {
        $kind = WhatsAppTurn::kind($event->prompt);

        if ($kind !== null) {
            $this->bridge->reply($event->text, $kind);
        }
    }
}
