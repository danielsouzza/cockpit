<?php

namespace App\Events;

use App\Models\DiscoveredProject;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushed when `projects:discover` finds a running, Traefik-fronted
 * container that isn't a Cockpit project yet — a *suggestion*, not a
 * registration. Distinct from ProjectDiscovered, which fires once the
 * candidate is actually onboarded (see ProjectOnboardingService) and
 * becomes a real project card. This one renders as a dismissable banner.
 */
class ProjectCandidateFound implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public DiscoveredProject $candidate) {}

    public static function broadcastFor(DiscoveredProject $candidate): void
    {
        try {
            broadcast(new self($candidate));
        } catch (Throwable $e) {
            Log::warning('ProjectCandidateFound broadcast failed, continuing without it.', [
                'discovered_project_id' => $candidate->id,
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
        return 'project.candidate.found';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'candidate' => [
                'id' => $this->candidate->id,
                'slug' => $this->candidate->slug,
                'name' => $this->candidate->name,
                'path' => $this->candidate->path,
            ],
        ];
    }
}
