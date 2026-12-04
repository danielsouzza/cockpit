<?php

namespace App\Jobs;

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Plano do próprio terminal aprovado no modal e turno encerrado: reabre o
 * `claude` (--resume, mesma conversa) no modo auto e manda executar.
 */
class ExecuteApprovedPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $agentSessionId) {}

    public function handle(DispatchSessionService $dispatcher): void
    {
        $session = AgentSession::find($this->agentSessionId);

        if ($session) {
            $dispatcher->deliver($session, Approvals::PLAN_EXECUTE_PROMPT, restart: true, permissionMode: 'auto');
        }
    }
}
