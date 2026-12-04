<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * agent-runner: o modo da sessão em chat mudou (menu, shift-tab, o próprio
 * CLI ao sair do plano). Guardado, o reiniciar e as reaberturas voltam nele.
 */
class AgentSessionModeController extends Controller
{
    public function __invoke(Request $request, AgentSession $agentSession): JsonResponse
    {
        $mode = $request->validate(['mode' => ['required', 'string', Rule::in(AgentSession::PERMISSION_MODES)]])['mode'];

        $agentSession->update(['permission_mode' => $mode]);

        return response()->json(['ok' => true]);
    }
}
