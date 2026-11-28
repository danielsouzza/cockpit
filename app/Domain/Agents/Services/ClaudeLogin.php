<?php

namespace App\Domain\Agents\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Primeiro acesso: o `claude` roda dentro do agent-runner com a
 * ~/.claude do host montada, então logar uma vez serve pra todo
 * projeto. O dashboard abre um terminal só pra isso enquanto não houver
 * credencial.
 */
class ClaudeLogin
{
    /** null = agent-runner fora do ar (não dá pra saber). */
    public function loggedIn(): ?bool
    {
        try {
            $response = $this->runner()->get('/claude/status');
        } catch (Throwable) {
            return null;
        }

        return $response->successful() ? (bool) $response->json('logged_in') : null;
    }

    public function start(): bool
    {
        return $this->post('/claude/login');
    }

    public function stop(): bool
    {
        return $this->post('/claude/login/stop');
    }

    private function post(string $path): bool
    {
        try {
            return $this->runner()->post($path)->successful();
        } catch (Throwable) {
            return false;
        }
    }

    private function runner(): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))
            ->baseUrl(config('cockpit.agent_runner_url'))
            ->connectTimeout(1)
            ->timeout(5);
    }
}
