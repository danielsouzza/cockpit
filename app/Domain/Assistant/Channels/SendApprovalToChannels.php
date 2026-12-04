<?php

namespace App\Domain\Assistant\Channels;

use App\Domain\Assistant\DirectConversation;
use App\Events\ApprovalChanged;
use App\Models\AgentSession;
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

    public function __construct(private readonly ChannelRegistry $channels, private readonly DirectConversation $direct) {}

    public function handle(ApprovalChanged $event): void
    {
        $approval = $event->approval->fresh() ?? $event->approval;

        // O usuário está conversando direto com o chat que pediu: ele vê o
        // pedido lá. Sai com o lembrete, se ele não responder (CheckDirectWait).
        $session = $approval->agent_session_id ? AgentSession::find($approval->agent_session_id) : null;
        if ($approval->status === Approval::PENDING && $session && $this->direct->holds($session)) {
            return;
        }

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
