<?php

namespace App\Domain\Agents\Services;

use App\Models\AssistantTask;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenCodeDispatch
{
    public function enabled(): bool
    {
        try {
            $response = $this->runner(3)->get($this->url('/settings/opencode'));

            return $response->successful() && $response->json('configured') === true;
        } catch (ConnectionException) {
            return false;
        }
    }

    public function send(AssistantTask $task, bool $plan): string
    {
        $response = $this->runner(60)->post($this->url('/opencode/tasks'), [
            'directory' => $task->project->path,
            'text' => "{$task->marker()} {$task->instruction}",
            'plan' => $plan,
        ]);

        if ($response->status() === 409) {
            throw new RuntimeException($response->json('message') ?? 'O OpenCode está indisponível.', 409);
        }

        $id = $response->json('message_id');
        if (! $response->successful() || ! is_string($id)) {
            throw new RuntimeException('Não foi possível iniciar a tarefa no OpenCode.', 502);
        }

        return $id;
    }

    public function result(AssistantTask $task, string $message): ?array
    {
        try {
            $response = $this->runner(10)->get($this->url('/opencode/tasks/'.$message), [
                'directory' => $task->project->path,
            ]);

            return $response->successful() ? $response->json() : null;
        } catch (ConnectionException) {
            return null;
        }
    }

    private function runner(int $timeout): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))->acceptJson()->timeout($timeout);
    }

    private function url(string $path): string
    {
        return rtrim(config('cockpit.agent_runner_url'), '/').$path;
    }
}
