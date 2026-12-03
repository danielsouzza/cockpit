<?php

namespace App\Domain\Agents\Services;

use App\Domain\Agents\DTOs\AgentEventData;
use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantTasks;
use App\Events\AgentSessionUpdated;
use App\Jobs\AdvanceAssistantTask;
use App\Events\AssistantReplied;
use App\Jobs\ExecuteApprovedPlan;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Turns one hook event into an agent_sessions row and broadcasts the
 * update. See resolveSession() for how a row is found/adopted/created —
 * it's not a plain (project, claude_session_id) lookup, on purpose.
 */
class IngestAgentEventService
{
    public function __construct(private readonly AssistantTasks $tasks, private readonly Approvals $approvals) {}

    public function handle(AgentEventData $event): AgentSession
    {
        $project = Project::query()
            ->where('path', $event->projectPath)
            ->first();

        if (! $project) {
            throw new ModelNotFoundException("Unknown project path [{$event->projectPath}]. Register it in Cockpit first.");
        }

        $isFinished = in_array($event->status, [AgentSession::STATUS_AWAITING_REVIEW, AgentSession::STATUS_NEEDS_INPUT, AgentSession::STATUS_IDLE], true);

        $agentSession = $this->resolveSession($project, $event->sessionId);
        $previousStatus = $agentSession->status;

        $agentSession->fill(array_filter([
            'status' => $event->status,
            'summary' => $event->summary,
            'last_message' => $event->lastMessage,
        ], fn ($value) => $value !== null));

        // Merged, not overwritten: PostToolUse fires once per tool call
        // (one file at a time) throughout a turn, so each event only
        // knows about the file it just saw — union with whatever the
        // session has already touched, don't lose earlier ones.
        // Atividade só existe rodando; fora disso some.
        if ($event->status !== AgentSession::STATUS_RUNNING) {
            $agentSession->activity = null;
        } elseif ($event->activity !== null) {
            $agentSession->activity = $event->activity;
        }

        if ($event->filesChanged !== null) {
            $agentSession->files_changed = array_values(array_unique([
                ...($agentSession->files_changed ?? []),
                ...$event->filesChanged,
            ]));
        }

        if ($isFinished) {
            $agentSession->finished_at = now();
        }

        $agentSession->save();

        $agentSession->setRelation('project', $project);

        AgentSessionUpdated::broadcastFor($agentSession, $event->lastMessage, $event->step, $event->hookEvent);

        if ($project->isAssistant() && filled($event->lastMessage)) {
            AssistantReplied::dispatch($event->lastMessage);
        }

        $this->reportToAssistant($agentSession, $previousStatus, $event->lastMessage);

        return $agentSession;
    }

    /**
     * Avisa o assistente: tarefa dele que terminou (a resposta traz a
     * marca `[Cockpit #id concluída]` — turnos do usuário não contam) ou
     * projeto que começou a esperar o usuário. Em fila: o hook que chegou
     * aqui precisa responder rápido.
     */
    private function reportToAssistant(AgentSession $agentSession, ?string $previousStatus, ?string $lastMessage): void
    {
        if ($agentSession->project->isAssistant()) {
            return;
        }

        if ($agentSession->status === AgentSession::STATUS_AWAITING_REVIEW) {
            foreach ($this->tasks->complete($agentSession->project, $lastMessage) as $task) {
                NotifyAssistant::dispatch($agentSession->id, $agentSession->status, $task->id);
            }
        }

        if ($agentSession->status === AgentSession::STATUS_NEEDS_INPUT && $previousStatus !== AgentSession::STATUS_NEEDS_INPUT) {
            NotifyAssistant::dispatch($agentSession->id, $agentSession->status);
        }

        // Turno acabou com um plano do próprio terminal aprovado no modal:
        // reabre no auto e executa (ver Approvals::PLAN_APPROVED_REASON).
        if (in_array($agentSession->status, [AgentSession::STATUS_AWAITING_REVIEW, AgentSession::STATUS_IDLE], true)
            && $this->approvals->takeApprovedPlan($agentSession)) {
            ExecuteApprovedPlan::dispatch($agentSession->id);
        }

        // Turno acabou: plano aprovado vai executar, ou a próxima tarefa de
        // plano da fila começa. Em fila: reabrir o terminal leva segundos.
        if (in_array($agentSession->status, [AgentSession::STATUS_AWAITING_REVIEW, AgentSession::STATUS_IDLE], true)
            && AssistantTask::query()->where('project_id', $agentSession->project_id)->whereIn('status', [AssistantTask::STATUS_QUEUED, AssistantTask::STATUS_APPROVED])->exists()) {
            AdvanceAssistantTask::dispatch($agentSession->project_id);
        }
    }

    /**
     * A session is (project, claude_session_id) — but the row Cockpit
     * creates when you click "Iniciar terminal"/"Reconectar" starts with
     * claude_session_id = null (it doesn't learn the real one until the
     * first hook fires). A plain firstOrNew() on the real id would never
     * match that row — null != 'abc-123' — so it'd create a *second*
     * row instead of completing the one Cockpit is already tracking
     * (and agent-runner's live pty is registered under). Every message
     * typed would spawn another orphan row, and the page would end up
     * pointing at one no process was ever spawned for.
     *
     * So: exact match first: real ongoing session already linked.
     * Failing that, adopt this project's most recent still-nullable
     * placeholder row (what a fresh spawn left behind) instead of
     * minting a new one.
     *
     * There's a third case a plain placeholder check misses: agent-runner
     * self-heals a dead `--resume` target by spawning a *fresh* claude
     * process instead (see ptyRegistry.mjs resumeTargetExists) — same
     * pty-registry slot, but Claude Code hands out a brand new
     * claude_session_id for it. That row already has a (now-stale) real
     * id, not null, so it'd miss the placeholder branch above too and
     * mint an orphan row every single time a resume silently
     * fails — Cockpit's own "one terminal per folder" invariant
     * (agent-runner refuses a second live pty for the same path) makes
     * this safe: there's never a legitimate second concurrent session to
     * confuse it with, so just adopt the project's latest row outright.
     *
     * Only falls through to "new row" for a project with no Cockpit-side
     * row at all yet.
     */
    private function resolveSession(Project $project, string $claudeSessionId): AgentSession
    {
        $existing = AgentSession::query()
            ->where('project_id', $project->id)
            ->where('claude_session_id', $claudeSessionId)
            ->first();

        if ($existing) {
            return $existing;
        }

        $current = AgentSession::query()
            ->where('project_id', $project->id)
            ->latest('id')
            ->first();

        if ($current) {
            $current->claude_session_id = $claudeSessionId;
            $current->started_at ??= now();

            return $current;
        }

        return new AgentSession([
            'project_id' => $project->id,
            'claude_session_id' => $claudeSessionId,
            'started_at' => now(),
        ]);
    }
}
