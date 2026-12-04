<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantCrons;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;

/** agent-runner avisando que o `claude` de uma sessão saiu. */
class AgentSessionExitController extends Controller
{
    public function __invoke(AgentSession $agentSession, SessionLiveness $liveness, Approvals $approvals): JsonResponse
    {
        $liveness->markExited($agentSession);
        // Ninguém mais espera os pedidos dessa sessão: some do modal.
        $approvals->cancelForSession($agentSession);
        // O processo do assistente acabou: os crons dele acabaram junto.
        if ($agentSession->loadMissing('project')->project?->isAssistant()) {
            AssistantCrons::clear();
        }

        return response()->json(['id' => $agentSession->id, 'status' => $agentSession->status]);
    }
}
