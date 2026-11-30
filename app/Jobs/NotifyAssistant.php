<?php

namespace App\Jobs;

use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Types a "[Cockpit] …" notice into the voice assistant's terminal so it
 * tells the user, out loud, that a project finished or is waiting on
 * them. Only when the assistant is actually running — nobody is
 * listening otherwise, and it must not boot itself up for a notice.
 */
class NotifyAssistant implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $agentSessionId, public string $status) {}

    public function handle(AssistantWorkspace $assistant, SessionLiveness $liveness): void
    {
        $agentSession = AgentSession::with('project.parent')->find($this->agentSessionId);
        $assistantProject = Project::query()->where('kind', Project::KIND_ASSISTANT)->first();
        $assistantSession = $assistantProject?->agentSessions()->latest('id')->first();

        if (! $agentSession || ! $assistantSession || ! $liveness->isLive($assistantSession)) {
            return;
        }

        $assistant->send(self::message($agentSession, $this->status));
    }

    public static function message(AgentSession $agentSession, string $status): string
    {
        $project = $agentSession->project;
        $name = $project->parent?->name ?? $project->name;
        $where = $project->is_worktree ? "{$name} (branch {$project->branch})" : $name;

        if ($status === AgentSession::STATUS_NEEDS_INPUT) {
            return "[Cockpit] O projeto {$where} está esperando o usuário (permissão ou pergunta). Avise em uma frase que ele precisa abrir o terminal desse projeto.";
        }

        $reply = Str::of((string) $agentSession->last_message)->squish()->limit(1500)->toString();

        return "[Cockpit] O projeto {$where} terminou a instrução que você mandou."
            .($reply !== '' ? " Última resposta dele: «{$reply}»." : '')
            .' Conte ao usuário em uma frase o essencial.';
    }
}
