<?php

namespace App\Domain\Agents\Services;

use App\Domain\Agents\ContextCompaction;
use App\Domain\Agents\Accounts\AccountUsage;
use App\Domain\Agents\Approvals;
use App\Domain\Agents\DTOs\AgentEventData;
use App\Domain\Assistant\AssistantCrons;
use App\Domain\Assistant\AssistantTasks;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Domain\Assistant\Telegram\TelegramTopics;
use App\Jobs\SendTelegramProjectReply;
use App\Events\AgentSessionUpdated;
use App\Events\AssistantReplied;
use App\Jobs\AdvanceAssistantTask;
use App\Jobs\ExecuteApprovedPlan;
use App\Jobs\NotifyAssistant;
use App\Jobs\ReloadAssistantMcp;
use App\Jobs\RestartSession;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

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
            'context_tokens' => $event->contextTokens,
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

        // Fim do turno (Stop) manda o `git status` de agora: é a lista de
        // verdade e substitui. Somada pra sempre, ela só crescia (a sessão é
        // reaproveitada) e o broadcast passava do limite do Reverb.
        if ($event->filesChanged !== null) {
            $agentSession->files_changed = $event->hookEvent === 'Stop' ? array_values($event->filesChanged) : array_values(array_unique([
                ...($agentSession->files_changed ?? []),
                ...$event->filesChanged,
            ]));
        }

        if ($isFinished) {
            $agentSession->finished_at = now();
        }

        // Parado no limite e retomado por um prompt novo (usuário, assistente
        // ou o "continue"): deixa de esperar conta. Atividade atrasada do
        // turno que o limite cortou (PostToolUse) não conta, nem aviso do
        // Cockpit digitado no assistente parado ("[Cockpit] …"; tarefa pra
        // projeto é "[Cockpit #N]", essa é prompt de verdade).
        if ($event->hookEvent === 'UserPromptSubmit' && ! preg_match('/^\[Cockpit\]/', (string) $event->summary)) {
            $agentSession->limited_at = null;
        }

        $agentSession->save();

        $agentSession->setRelation('project', $project);

        AgentSessionUpdated::broadcastFor($agentSession, $event->lastMessage, $event->step, $event->hookEvent);

        if ($project->isAssistant()) {
            $this->trackCrons($event);
        }

        if ($project->isAssistant() && filled($event->lastMessage)) {
            AssistantReplied::dispatch($event->lastMessage, $agentSession->summary);
        } elseif (filled($event->lastMessage) && TurnOrigin::parse($agentSession->summary)?->channel === 'telegram') {
            $topics = app(TelegramTopics::class);
            if ($thread = $topics->thread($project->id)) {
                SendTelegramProjectReply::dispatch($topics->key(), $project->id, $thread, $event->lastMessage);
            }
        }

        // Ele mexeu nos próprios MCPs neste turno: reinicia pra carregar.
        if ($project->isAssistant() && $agentSession->status === AgentSession::STATUS_AWAITING_REVIEW && Cache::pull(AssistantWorkspace::RELOAD_KEY)) {
            ReloadAssistantMcp::dispatch();
        }

        // Conta principal ou modelo trocados no meio da resposta: reabre agora
        // que o turno acabou (ClaudeAccounts::makePrimary, AssistantModel).
        if ($agentSession->restart_pending && in_array($agentSession->status, [AgentSession::STATUS_AWAITING_REVIEW, AgentSession::STATUS_IDLE], true)) {
            $agentSession->update(['restart_pending' => false]);
            RestartSession::dispatch($agentSession->id);
        }

        $this->reportToAssistant($agentSession, $previousStatus, $event->lastMessage);
        $this->warnIfContextRunsAway($agentSession, $event->contextTokens);

        // Conta perto do fim: a compactação que esperava o turno acabar.
        AccountUsage::afterTurn($agentSession);

        return $agentSession;
    }

    /**
     * Avisa o assistente: tarefa dele que terminou (a resposta traz a
     * marca `[Cockpit #id concluída]` — turnos do usuário não contam) ou
     * projeto que começou a esperar o usuário. Em fila: o hook que chegou
     * aqui precisa responder rápido.
     */
    /**
     * Esperando o usuário: avisa por pedido novo no Cockpit (o mesmo pedido
     * passa por needs_input mais de uma vez — PreToolUse e PermissionRequest
     * — e cada aviso é um turno do assistente). Sem pedido no Cockpit (menu
     * do terminal), na mudança de status, como antes.
     */
    private function newWait(AgentSession $agentSession, ?string $previousStatus): bool
    {
        $pending = Approval::query()->pending()->where('project_id', $agentSession->project_id)->pluck('id')->all();

        if ($pending === []) {
            return $previousStatus !== AgentSession::STATUS_NEEDS_INPUT;
        }

        $key = "assistant.notified-approvals.{$agentSession->id}";
        $known = Cache::get($key, []);
        Cache::put($key, array_values(array_unique([...$known, ...$pending])), now()->addDay());

        return array_diff($pending, $known) !== [];
    }

    /**
     * A conversa de um projeto passou bem da janela de compactação: a
     * compactação do Claude Code não está agindo e cada turno fica caro.
     * O assistente fica sabendo, uma vez por sessão.
     */
    private function warnIfContextRunsAway(AgentSession $agentSession, ?int $tokens): void
    {
        if (! ContextCompaction::enabled()) {
            return;
        }

        $limit = (int) config('cockpit.context.project.window') * (float) config('cockpit.context.warn_ratio');

        if ($tokens === null || $tokens <= $limit || $agentSession->project->isAssistant()) {
            return;
        }

        if (Cache::add("assistant.context-warned.{$agentSession->id}", true, now()->addDay())) {
            $thousands = intdiv($tokens, 1000);
            NotifyAssistant::dispatch($agentSession->id, 'context', null, "A conversa do projeto {$agentSession->project->name} está com {$thousands} mil tokens, acima do limite de compactação: cada turno dele relê tudo isso e gasta muito. Avise o usuário em uma frase; ele pode pedir pra compactar (/compact) ou recomeçar.");
        }
    }

    /**
     * Crons do assistente: criou/apagou (PostToolUse), disparou (o prompt
     * dele abriu o turno), ou o processo acabou (morreram junto).
     */
    private function trackCrons(AgentEventData $event): void
    {
        if ($event->cron !== null) {
            AssistantCrons::record($event->cron);
        }

        if ($event->hookEvent === 'UserPromptSubmit' && filled($event->summary)) {
            AssistantCrons::fired($event->summary);
        }

        if ($event->hookEvent === 'SessionEnd') {
            AssistantCrons::clear();
        }
    }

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

        if ($agentSession->status === AgentSession::STATUS_NEEDS_INPUT && $this->newWait($agentSession, $previousStatus)) {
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
