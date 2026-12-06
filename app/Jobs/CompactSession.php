<?php

namespace App\Jobs;

use App\Domain\Agents\ContextCompaction;
use App\Domain\Agents\Accounts\AccountUsage;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Manda /compact pra sessão (chat ou terminal), antes de a conta dela
 * acabar (AccountUsage). O /compact não dispara UserPromptSubmit nem Stop
 * (só PreCompact/PostCompact), então o status da sessão não muda.
 */
class CompactSession implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $agentSessionId) {}

    public function handle(DispatchSessionService $dispatcher): void
    {
        if (! ContextCompaction::enabled()) {
            return;
        }

        $session = AgentSession::find($this->agentSessionId);

        // Começou outro turno até a fila rodar: no meio dele, nunca.
        if (! $session || AccountUsage::busy($session)) {
            return;
        }

        $dispatcher->type($session, '/compact');
    }
}
