<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SessionLiveness;
use App\Http\Controllers\Controller;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the voice assistant's `projects` MCP server talks to
 * (agent-runner/src/mcp/projects.mjs). Same shared-token auth as the
 * hook endpoints. Never exposes the assistant's own row.
 */
class AssistantController extends Controller
{
    public function __construct(
        private readonly DispatchSessionService $dispatcher,
        private readonly SessionLiveness $liveness,
    ) {}

    public function index(): JsonResponse
    {
        $this->liveness->reconcile();

        $projects = Project::query()
            ->userProjects()
            ->with(['parent', 'latestSession'])
            ->orderBy('name')
            ->get()
            ->map(fn (Project $project) => $this->present($project));

        return response()->json(['projects' => $projects]);
    }

    public function show(Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $project->load(['parent', 'latestSession']);

        return response()->json([
            ...$this->present($project),
            'last_message' => $project->latestSession?->last_message,
            'files_changed' => $project->latestSession?->files_changed ?? [],
        ]);
    }

    /**
     * Starts the project's terminal if needed and types the instruction.
     * A project mid-turn still gets it: `claude` queues typed input.
     */
    public function instruct(Request $request, Project $project): JsonResponse
    {
        abort_if($project->isAssistant(), 404);

        $text = $request->validate(['text' => ['required', 'string', 'max:20000']])['text'];

        $agentSession = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        $queued = $agentSession->status === AgentSession::STATUS_RUNNING;

        if (! $this->dispatcher->deliver($agentSession, $text)) {
            return response()->json(['message' => 'Não consegui abrir o terminal desse projeto (agent-runner fora do ar?).'], 502);
        }

        $agentSession->update(['dispatched_by_assistant' => true]);

        return response()->json(['ok' => true, 'queued' => $queued]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Project $project): array
    {
        $session = $project->latestSession;

        return [
            'id' => $project->id,
            'name' => $project->name,
            'project' => $project->parent?->name ?? $project->name,
            'is_instance' => (bool) $project->is_worktree,
            'branch' => $project->branch,
            'status' => $session?->status ?? AgentSession::STATUS_IDLE,
            'last_prompt' => $session?->summary,
            'last_activity_at' => $session?->finished_at ?? $session?->started_at,
        ];
    }
}
