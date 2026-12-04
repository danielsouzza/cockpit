<?php

namespace App\Events;

use App\Models\Project;
use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * O chat de um projeto terminou, o usuário conversava direto com ele e não
 * respondeu no prazo (CheckDirectWait). Frase pronta, sem IA: o dock fala
 * (se não estiver mudo) e o centro de notificações mostra.
 */
class DirectChatWaiting implements ShouldBroadcastNow
{
    public function __construct(public Project $project, public string $text) {}

    public static function broadcastFor(Project $project, string $text): void
    {
        try {
            broadcast(new self($project, $text));
        } catch (Throwable $e) {
            Log::warning('DirectChatWaiting broadcast failed.', ['error' => $e->getMessage()]);
        }
    }

    public function broadcastOn(): array
    {
        return [new Channel('projects')];
    }

    public function broadcastAs(): string
    {
        return 'direct-chat.waiting';
    }

    public function broadcastWith(): array
    {
        return ['project_id' => $this->project->id, 'project_name' => $this->project->name, 'text' => $this->text, 'at' => now()->timestamp];
    }
}
