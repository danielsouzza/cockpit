<?php

namespace App\Jobs;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * MCP do assistente mudou (AssistantMcpController): no fim do turno em
 * que ele adicionou/removeu, reinicia o `claude` dele — o .mcp.json só é
 * lido na inicialização. Retoma a mesma conversa (resume).
 */
class ReloadAssistantMcp implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(AssistantWorkspace $workspace, DispatchSessionService $dispatcher): void
    {
        $dispatcher->ensureSpawned($workspace->session(), trustFolder: true, restart: true);
    }
}
