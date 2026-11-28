<?php

namespace App\Events;

use App\Models\Project;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushed to the dashboard when `projects:discover` finds a project it
 * didn't know about yet — purely informational, same "poucos segundos"
 * spirit as AgentSessionUpdated: you shouldn't need to refresh the page
 * to see a newly-discovered project show up.
 */
class ProjectDiscovered implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Project $project) {}

    public static function broadcastFor(Project $project): void
    {
        try {
            broadcast(new self($project));
        } catch (Throwable $e) {
            Log::warning('ProjectDiscovered broadcast failed, continuing without it.', [
                'project_id' => $project->id,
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
        return 'project.discovered';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            // Shape matches DashboardController::present() — the
            // frontend appends this straight into the projects list,
            // same fields ProjectCard already expects.
            'project' => [
                'id' => $this->project->id,
                'name' => $this->project->name,
                'slug' => $this->project->slug,
                'branch' => $this->project->branch,
                'is_worktree' => $this->project->is_worktree,
                'status' => 'idle',
                'summary' => null,
                'updated_at' => null,
                'instances' => [],
            ],
        ];
    }
}
