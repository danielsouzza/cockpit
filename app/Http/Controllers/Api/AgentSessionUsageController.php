<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Accounts\AccountUsage;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** agent-runner: uso da conta desta sessão (rate_limit_event do Claude Code). */
class AgentSessionUsageController extends Controller
{
    private const STATUS = ['allowed', 'allowed_warning', 'rejected'];

    public function __invoke(Request $request, AgentSession $agentSession, AccountUsage $usage): JsonResponse
    {
        $window = fn (string $name) => [
            $name => ['array'],
            "{$name}.utilization" => ["required_with:{$name}", 'numeric', 'min:0', 'max:10'],
            "{$name}.resets_at" => ["required_with:{$name}", 'integer'],
            "{$name}.status" => ['nullable', Rule::in(self::STATUS)],
            "{$name}.surpassed_threshold" => ['nullable', 'numeric', 'min:0', 'max:10'],
        ];

        $data = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUS)],
            ...$window('five_hour'),
            ...$window('seven_day'),
        ]);

        $usage->record($agentSession, $data);

        return response()->json(['ok' => true]);
    }
}
