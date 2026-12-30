<?php

namespace App\Events;

use App\Domain\Assistant\AssistantSteps;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

    /** Arquivos alterados que vão no evento (a tela mostra os primeiros). */
    public const FILES = 200;

    /** Caracteres de narração/raciocínio de um passo do assistente. */
    public const STEP_TEXT = 4000;

    /**
     * $lastMessage: the turn's final message, only when this event comes
     * from the Stop hook that carried it. Broadcast for the assistant's
     * own session only — it's what the browser speaks.
     *
     * $step: the tool the assistant is about to run (PreToolUse), with
     * what it wrote/thought before it — the dock's live "ver mais".
     * $hookEvent: which hook produced this update (UserPromptSubmit =
     * a new turn started; "Interrupt" = the user stopped it).
     *
     * @param  array{tool: string, input?: ?array, narration?: ?string, thinking?: ?string}|null  $step
     */
    public function __construct(
        public AgentSession $agentSession,
        public ?string $lastMessage = null,
        public ?array $step = null,
        public ?string $hookEvent = null,
    ) {}

    /**
     * Broadcast without letting a Reverb hiccup take down the caller.
     * The ingestion endpoints that call this are fed by external
     * processes (hook script, agent-runner) — a failed push here must
     * never turn into an HTTP 500 back to them or a retry of real work.
     * The database row (source of truth) is already saved by the time
     * this runs; a missed push just means the UI catches up on next
     * reload instead of instantly.
     */
    public static function broadcastFor(AgentSession $agentSession, ?string $lastMessage = null, ?array $step = null, ?string $hookEvent = null): void
    {
        try {
            broadcast(new self($agentSession, $lastMessage, $step, $hookEvent));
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
            'hook_event' => $this->hookEvent,
            'step' => $isAssistant && $this->step !== null ? $this->describeStep($this->step) : null,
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
                'account' => ClaudeAccount::find($this->agentSession->claude_account_id)?->name,
                // A tela mostra os primeiros; a contagem é a de verdade.
                'files_changed' => array_slice($this->agentSession->files_changed ?? [], 0, self::FILES),
                'files_count' => count($this->agentSession->files_changed ?? []),
                'started_at' => $this->agentSession->started_at,
                'finished_at' => $this->agentSession->finished_at,
            ],
        ];
    }

    /**
     * @param  array{tool: string, input?: ?array, narration?: ?string, thinking?: ?string}  $step
     * @return array{tool: string, label: string, detail: ?string, narration: ?string, thinking: ?string}
     */
    private function describeStep(array $step): array
    {
        return [
            'tool' => $step['tool'],
            ...app(AssistantSteps::class)->describe($step['tool'], (array) ($step['input'] ?? [])),
            'narration' => self::cut($step['narration'] ?? null),
            'thinking' => self::cut($step['thinking'] ?? null),
        ];
    }

    /** Narração e raciocínio do passo são o "ver mais" do dock: o começo basta. */
    private static function cut(?string $text): ?string
    {
        return $text === null ? null : Str::limit($text, self::STEP_TEXT, '…');
    }
}
