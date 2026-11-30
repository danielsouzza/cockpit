<?php

namespace App\Events;

use App\Models\ClaudeAccount;
use App\Models\Project;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Conta do Claude de um projeto bateu no limite — e pra qual foi trocada
 * (null = não trocou: troca automática desligada ou nenhuma livre).
 */
class ClaudeAccountSwitched implements ShouldBroadcastNow
{
    public function __construct(public Project $project, public ClaudeAccount $from, public ?ClaudeAccount $to) {}

    public static function broadcastFor(Project $project, ClaudeAccount $from, ?ClaudeAccount $to): void
    {
        try {
            broadcast(new self($project, $from, $to));
        } catch (Throwable $e) {
            Log::warning('ClaudeAccountSwitched broadcast failed.', ['error' => $e->getMessage()]);
        }
    }

    public function broadcastOn(): array
    {
        return [new Channel('projects')];
    }

    public function broadcastAs(): string
    {
        return 'claude-account.limited';
    }

    public function broadcastWith(): array
    {
        return [
            'project_id' => $this->project->id,
            'project_name' => $this->project->name,
            'from' => $this->from->name,
            'to' => $this->to?->name,
            'resets_at' => $this->from->limited_until?->toIso8601String(),
        ];
    }
}
