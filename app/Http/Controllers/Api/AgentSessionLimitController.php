<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\HandleUsageLimit;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** agent-runner: o `claude` desta sessão bateu no limite da conta. */
class AgentSessionLimitController extends Controller
{
    public function __invoke(Request $request, AgentSession $agentSession): JsonResponse
    {
        $message = $request->validate(['message' => ['required', 'string', 'max:500']])['message'];

        HandleUsageLimit::dispatch($agentSession, $message);

        return response()->json(['ok' => true]);
    }
}
