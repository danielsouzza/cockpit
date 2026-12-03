<?php

namespace App\Domain\Assistant\Channels;

use App\Events\ApprovalChanged;
use App\Models\Approval;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pedido dos agentes → canais com botões (HandlesApprovals): pendente
 * abre a mensagem; respondido (em qualquer lugar) ou expirado fecha.
 */
class SendApprovalToChannels implements ShouldQueue
{
    public int $tries = 1;

    public function __construct(private readonly ChannelRegistry $channels) {}

    public function handle(ApprovalChanged $event): void
    {
        $approval = $event->approval->fresh() ?? $event->approval;

        foreach ($this->channels->withApprovals() as $channel) {
            try {
                $approval->status === Approval::PENDING
                    ? $channel->sendApproval($approval)
                    : $channel->closeApproval($approval);
            } catch (Throwable $e) {
                Log::warning("Canal {$channel->key()} não mostrou o pedido #{$approval->id}.", ['error' => $e->getMessage()]);
            }
        }
    }
}
