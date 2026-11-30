<?php

namespace App\Events;

use App\Models\AgentSession;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushed to the dashboard whenever a project's session status changes —
 * always from a hook event (Fase 1); the agent-runner itself never
 * reports session state directly, it just spawns the terminal process
 * the hooks then observe. Broadcast now (not queued) — this is the
 * whole point of "poucos segundos".
 */
class AgentSessionUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * $lastMessage: the turn's final message, only when this event comes
     * from the Stop hook that carried it. Broadcast for the assistant's
     * own session only — it's what the browser speaks.
     */
    public function __construct(public AgentSession $agentSession, public ?string $lastMessage = null) {}

    /**
     * Broadcast without letting a Reverb hiccup take down the caller.
     * The ingestion endpoints that call this are fed by external
     * processes (hook script, agent-runner) — a failed push here must
     * never turn into an HTTP 500 back to them or a retry of real work.
     * The database row (source of truth) is already saved by the time
     * this runs; a missed push just means the UI catches up on next
     * reload instead of instantly.
     */
    public static function broadcastFor(AgentSession $agentSession, ?string $lastMessage = null): void
    {
        try {
            broadcast(new self($agentSession, $lastMessage));
        } catch (Throwable $e) {
            Log::warning('AgentSessionUpdated broadcast failed, continuing without it.', [
                'agent_session_id' => $agentSession->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('projects'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'agent-session.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $this->agentSession->loadMissing('project.parent');
        $isAssistant = $this->agentSession->project->isAssistant();

        return [
            'is_assistant' => $isAssistant,
            'last_message' => $isAssistant ? $this->lastMessage : null,
            'project_id' => $this->agentSession->project_id,
            'project_slug' => $this->agentSession->project->slug,
            'project_name' => $this->agentSession->project->name,
            'project_branch' => $this->agentSession->project->branch,
            'parent_project_id' => $this->agentSession->project->parent_project_id,
            'parent_project_name' => $this->agentSession->project->parent?->name,
            'agent_session' => [
                'id' => $this->agentSession->id,
                'status' => $this->agentSession->status,
                'summary' => $this->agentSession->summary,
                'activity' => $this->agentSession->activity,
                'files_changed' => $this->agentSession->files_changed,
                'started_at' => $this->agentSession->started_at,
                'finished_at' => $this->agentSession->finished_at,
            ],
        ];
    }
}
