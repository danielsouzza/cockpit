<?php

namespace App\Events;

use App\Domain\Agents\Approvals;
use App\Models\Approval;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pedido de aprovação criado ou resolvido — o modal global abre, troca ou
 * fecha o card. Mesmo canal do status das sessões.
 */
class ApprovalUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Approval $approval) {}

    /** Broadcast que não derruba quem chamou (o hook espera a resposta HTTP). */
    public static function broadcastFor(Approval $approval): void
    {
        try {
            broadcast(new self($approval));
        } catch (Throwable $e) {
            Log::warning('ApprovalUpdated broadcast failed, continuing without it.', ['approval_id' => $approval->id, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new Channel('projects')];
    }

    public function broadcastAs(): string
    {
        return 'approval.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return ['approval' => Approvals::present($this->approval)];
    }
}
