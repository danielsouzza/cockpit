<?php

namespace App\Domain\Assistant\Channels;

use App\Events\AssistantReplied;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resposta do assistente → canais (TurnOrigin): a do que veio de um canal
 * volta só pra ele; a de um aviso de projeto vai pra todos (cada um
 * descarta se os avisos dele estiverem desligados). Em fila: o hook que
 * trouxe a resposta precisa responder rápido, e um canal pode estar fora.
 */
class ForwardReplyToChannels implements ShouldQueue
{
    public int $tries = 1;

    public function __construct(private readonly ChannelRegistry $channels) {}

    public function handle(AssistantReplied $event): void
    {
        $origin = TurnOrigin::parse($event->prompt);

        if ($origin === null) {
            return;
        }

        $targets = $origin->kind === TurnOrigin::REPLY
            ? array_filter([$this->channels->get($origin->channel)])
            : $this->channels->all();

        foreach ($targets as $channel) {
            // Um canal fora do ar não impede os outros.
            try {
                $channel->deliver($event->text, $origin->kind);
            } catch (Throwable $e) {
                Log::warning("Canal {$channel->key()} não entregou a resposta do assistente.", ['error' => $e->getMessage()]);
            }
        }
    }
}
