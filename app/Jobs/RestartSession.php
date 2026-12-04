<?php

namespace App\Jobs;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reabre o `claude` de uma sessão continuando a conversa (--resume), com a
 * conta e o modelo de agora: a troca (conta principal, modelo do
 * assistente) que chegou no meio de uma resposta, no fim do turno. Em
 * fila: o hook do fim do turno precisa de resposta rápida.
 */
class RestartSession implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $agentSessionId) {}

    public function handle(DispatchSessionService $dispatcher): void
    {
        if ($session = AgentSession::find($this->agentSessionId)) {
            $dispatcher->spawn($session, restart: true);
        }
    }
}
