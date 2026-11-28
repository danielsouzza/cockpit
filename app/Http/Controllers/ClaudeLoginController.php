<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\ClaudeLogin;
use Illuminate\Http\JsonResponse;

class ClaudeLoginController extends Controller
{
    public function __construct(private ClaudeLogin $login) {}

    public function store(): JsonResponse
    {
        return $this->login->start()
            ? response()->json(['ok' => true])
            : response()->json(['message' => 'agent-runner não respondeu.'], 502);
    }

    public function status(): JsonResponse
    {
        return response()->json(['logged_in' => $this->login->loggedIn()]);
    }

    public function destroy(): JsonResponse
    {
        $this->login->stop();

        return response()->json(['ok' => true]);
    }
}
