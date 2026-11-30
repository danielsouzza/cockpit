<?php

namespace App\Jobs;

use App\Domain\Agents\Accounts\AccountFailover;
use App\Models\AgentSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Fila: o agent-runner avisa e segue; a troca (que chama o runner de volta) roda aqui. */
class HandleUsageLimit implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public AgentSession $session, public string $message) {}

    public function handle(AccountFailover $failover): void
    {
        $failover->handle($this->session, $this->message);
    }
}
