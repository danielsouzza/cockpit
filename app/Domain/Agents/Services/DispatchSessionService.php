<?php

namespace App\Domain\Agents\Services;

use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Creates agent_sessions rows and asks agent-runner to spawn (or ensure
 * the existence of) a real `claude` terminal process for them. Once
 * spawned, all actual interaction happens over a WebSocket straight
 * between the browser and agent-runner — this class is only ever
 * involved at "make sure a process exists", never in the conversation
 * itself. See agent-runner/README.md.
 */
class DispatchSessionService
{
    public function __construct(private ProjectOnboardingService $onboarding) {}

    /**
     * Idempotent from the caller's point of view: agent-runner itself
     * decides whether this is a fresh spawn, a "already running, no-op"
     * (opening the WS is enough), or a `--resume` respawn after the
     * process died — see PtyRegistry.spawn() in agent-runner.
     */
    /**
     * $initialPrompt: vira o 1º prompt do `claude` (argumento da CLI). Se
     * o processo já estava vivo, é digitado no terminal dele.
     */
    public function spawn(AgentSession $agentSession, ?string $initialPrompt = null): AgentSession
    {
        $agentSession->load('project');
        $token = config('cockpit.hook_token');

        // Sem hook = sem status no Cockpit. Garante antes de subir o
        // `claude` (que lê os hooks só na inicialização) — cobre
        // instâncias criadas antes disso e hook apagado à mão.
        try {
            $this->onboarding->installHooks($agentSession->project->path);
        } catch (Throwable $e) {
            Log::warning('Could not ensure Cockpit hooks before spawn.', ['path' => $agentSession->project->path, 'error' => $e->getMessage()]);
        }

        try {
            $response = Http::withToken($token)
                ->timeout(10)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/spawn", [
                    'project_path' => $agentSession->project->path,
                    'resume_session_id' => $agentSession->claude_session_id,
                    'permission_mode' => $agentSession->permission_mode,
                    'initial_prompt' => $initialPrompt,
                ]);

            $data = $response->successful() ? $response->json() : null;

            if ($initialPrompt && ($data['status'] ?? null) === 'already_running') {
                Http::withToken($token)->timeout(10)
                    ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/input", ['data' => $initialPrompt."\r"]);
            }

            if ($data && ($data['transcript_path'] ?? null)) {
                $agentSession->update(['transcript_path' => $data['transcript_path']]);
            }

            if (! $response->successful()) {
                Log::warning('agent-runner refused to spawn.', ['status' => $response->status(), 'body' => $response->body()]);
            }
        } catch (Throwable $e) {
            Log::error('Failed to reach agent-runner.', ['error' => $e->getMessage()]);
        }

        AgentSessionUpdated::broadcastFor($agentSession->fresh('project'));

        return $agentSession;
    }

    /**
     * Fase 4: work-item drag-drop. Spawns like normal, then types the
     * prompt into the freshly-spawned pty itself — no browser involved
     * at this point, the card was dropped on the dashboard, not typed
     * into an open terminal. A brief pause first: `claude`'s own TUI
     * needs a moment to attach its input handler after the process
     * starts — sending immediately risked the prompt arriving before
     * anything was listening (confirmed empirically, not theoretical).
     */
    public function spawnWithPrompt(AgentSession $agentSession, string $prompt): AgentSession
    {
        $this->spawn($agentSession);

        sleep(2);

        $token = config('cockpit.hook_token');

        try {
            Http::withToken($token)
                ->timeout(10)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/input", [
                    'data' => $prompt."\n",
                ]);
        } catch (Throwable $e) {
            Log::error('Failed to type initial prompt into terminal.', ['error' => $e->getMessage()]);
        }

        return $agentSession;
    }
}
