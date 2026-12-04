<?php

namespace App\Http\Controllers\Api;

use App\Events\AgentSessionUpdated;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;

/**
 * agent-runner: um turno desta sessão foi interrompido (Parar do chat, Esc,
 * teclar). O hook Stop não roda numa interrupção, então a sessão sairia de
 * "rodando" só no próximo turno — e o dock ficava em "Pensando…".
 */
class AgentSessionInterruptedController extends Controller
{
    public function __invoke(AgentSession $agentSession): JsonResponse
    {
        if (in_array($agentSession->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true)) {
            $agentSession->update(['status' => AgentSession::STATUS_IDLE, 'activity' => null]);
            AgentSessionUpdated::broadcastFor($agentSession->load('project'), hookEvent: 'Interrupt');
        }

        return response()->json(['ok' => true]);
    }
}
