<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Services\SessionLiveness;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;

/** agent-runner avisando que o `claude` de uma sessão saiu. */
class AgentSessionExitController extends Controller
{
    public function __invoke(AgentSession $agentSession, SessionLiveness $liveness): JsonResponse
    {
        $liveness->markExited($agentSession);

        return response()->json(['id' => $agentSession->id, 'status' => $agentSession->status]);
    }
}
