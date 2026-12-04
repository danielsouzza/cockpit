<?php

namespace App\Domain\Agents;

use App\Domain\Assistant\AssistantTasks;
use App\Events\ApprovalChanged;
use App\Events\ApprovalUpdated;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Pedidos dos agentes que esperam o usuário, respondidos pelo modal do
 * Cockpit em vez do terminal. O hook do projeto (scripts/cockpit-hook.php,
 * só dentro do agent-runner) cria o pedido e fica consultando até ele
 * sair de pending; aqui se monta o JSON que ele devolve ao Claude Code,
 * no formato dos hooks:
 *
 * - permission (PermissionRequest): decision.behavior allow|deny,
 *   updatedPermissions = a sugestão do Claude escolhida ("permitir sempre");
 * - question (PreToolUse de AskUserQuestion): allow + updatedInput com
 *   `answers` (pergunta → rótulo; múltipla separada por vírgula);
 * - plan (PreToolUse de ExitPlanMode): allow com a entrada original, ou
 *   deny com o comentário. Plano de tarefa do assistente (modo plano):
 *   aprovar também é deny, com AssistantTasks::APPROVED_REASON — o turno
 *   acaba e o projeto reabre no auto pra executar (ver AssistantTasks).
 *
 * hook_output null = o hook sai sem decidir e o terminal pergunta como
 * sempre ("responder no terminal").
 */
class Approvals
{
    /** @param  array<string, mixed>  $payload */
    /**
     * Plano do próprio terminal aprovado no modal. Liberar o ExitPlanMode pelo
     * hook faz o Claude Code sair do plano pro modo manual; então nega com este
     * motivo, e no fim do turno o Cockpit reabre o terminal no auto pra
     * executar (ExecuteApprovedPlan), como já faz com as tarefas do assistente.
     */
    public const PLAN_APPROVED_REASON = 'Plano aprovado pelo usuário no Cockpit. O Cockpit vai reabrir você no modo auto pra executar: encerre este turno agora, sem fazer mais nada.';

    public const PLAN_EXECUTE_PROMPT = 'Plano aprovado pelo usuário. Execute agora o plano que você apresentou.';

    private const APPROVED_PLAN_KEY = 'approvals.plan-approved.';

    public function create(Project $project, string $kind, string $toolName, array $payload): Approval
    {
        $approval = Approval::create([
            'project_id' => $project->id,
            'agent_session_id' => $project->agentSessions()->latest('id')->value('id'),
            'kind' => $kind,
            'tool_name' => $toolName,
            'payload' => $payload,
        ]);

        $this->changed($approval);

        return $approval;
    }

    /**
     * @param  array{decision?: string, message?: ?string, suggestion?: ?int, answers?: array<string, string|array<int, string>>}  $answer
     *
     * @throws RuntimeException pedido que não está mais pendente
     */
    public function answer(Approval $approval, array $answer): Approval
    {
        if ($approval->status !== Approval::PENDING) {
            throw new RuntimeException('Esse pedido já foi resolvido.');
        }

        $planTask = $approval->kind === 'plan' ? app(AssistantTasks::class)->planningTask($approval->project) : null;
        $approvesTask = $planTask !== null && ($answer['decision'] ?? 'allow') === 'allow';
        $approvesOwnPlan = $approval->kind === 'plan' && $planTask === null && ($answer['decision'] ?? 'allow') === 'allow';

        $output = match (true) {
            ($answer['decision'] ?? null) === 'terminal' => null,
            $approvesTask => ['hookSpecificOutput' => ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => AssistantTasks::APPROVED_REASON]],
            $approvesOwnPlan => ['hookSpecificOutput' => ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => self::PLAN_APPROVED_REASON]],
            default => $this->hookOutput($approval, $answer),
        };

        // Só grava se ainda estiver pendente: o modal, o Telegram e o
        // assistente podem responder ao mesmo tempo, e o hook pode ter
        // desistido (vencido) — vale o primeiro.
        $answered = Approval::query()->whereKey($approval->id)->pending()->update([
            'status' => Approval::ANSWERED,
            'hook_output' => json_encode($output),
            'answered_at' => now(),
        ]);

        if ($answered === 0) {
            throw new RuntimeException('Esse pedido já foi resolvido.');
        }

        $approval->refresh();

        if ($approvesTask) {
            $planTask->update(['status' => AssistantTask::STATUS_APPROVED]);
        }

        if ($approvesOwnPlan && $approval->agent_session_id) {
            Cache::put(self::APPROVED_PLAN_KEY.$approval->agent_session_id, true, now()->addHour());
        }

        $this->changed($approval);

        return $approval;
    }

    /** Fim de turno: havia plano aprovado esperando? (uma vez só) */
    public function takeApprovedPlan(AgentSession $session): bool
    {
        return (bool) Cache::pull(self::APPROVED_PLAN_KEY.$session->id, false);
    }

    /**
     * O pedido venceu sem resposta (o hook desistiu) e o terminal está
     * perguntando: a resposta continua sendo do usuário, no terminal.
     */
    public static function expiredWait(Project $project): bool
    {
        $session = $project->agentSessions()->latest('id')->first();

        return $session?->status === AgentSession::STATUS_NEEDS_INPUT
            && Approval::query()->where('project_id', $project->id)->latest('id')->value('status') === Approval::EXPIRED;
    }

    /** Hook desistiu de esperar (timeout): o terminal assume. */
    public function expire(Approval $approval): void
    {
        $this->close(Approval::query()->whereKey($approval->id)->pending()->get(), Approval::EXPIRED);
    }

    /**
     * Respondido no terminal: o PostToolUse da mesma ferramenta, com a mesma
     * entrada, chegou — o pedido igual ainda pendente não vale mais.
     *
     * @param  array<string, mixed>  $toolInput
     */
    public function resolveFromTerminal(Project $project, string $toolName, array $toolInput): void
    {
        $matches = Approval::query()->pending()->where('project_id', $project->id)->where('tool_name', $toolName)->get()
            ->filter(fn (Approval $a) => ($a->payload['tool_input'] ?? null) == $toolInput);

        $this->close($matches, Approval::CANCELLED);
    }

    /** O `claude` da sessão saiu: nada mais espera os pedidos dela. */
    public function cancelForSession(AgentSession $session): void
    {
        $this->close(Approval::query()->pending()->where('agent_session_id', $session->id)->get(), Approval::CANCELLED);
    }

    /** @return array<string, mixed> o que a tela precisa pra mostrar o card */
    public static function present(Approval $approval): array
    {
        $approval->loadMissing('project');

        return [
            'id' => $approval->id,
            'kind' => $approval->kind,
            'status' => $approval->status,
            'tool_name' => $approval->tool_name,
            'payload' => $approval->payload,
            'project' => ['id' => $approval->project->id, 'name' => $approval->project->name],
            // Plano de uma tarefa do assistente: aprovar executa no modo auto.
            'task' => $approval->kind === 'plan' && $approval->status === Approval::PENDING && ($task = app(AssistantTasks::class)->planningTask($approval->project))
                ? ['id' => $task->id]
                : null,
            'created_at' => $approval->created_at?->toIso8601String(),
        ];
    }

    /** Navegador (broadcast) e canais de fora (Telegram) ficam sabendo. */
    private function changed(Approval $approval): void
    {
        ApprovalUpdated::broadcastFor($approval);
        ApprovalChanged::dispatch($approval);
    }

    /** @param  iterable<Approval>  $approvals */
    private function close(iterable $approvals, string $status): void
    {
        foreach ($approvals as $approval) {
            $approval->update(['status' => $status]);
            $this->changed($approval);
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function hookOutput(Approval $approval, array $answer): array
    {
        $allow = ($answer['decision'] ?? 'allow') === 'allow';
        $message = trim((string) ($answer['message'] ?? ''));
        $toolInput = $approval->payload['tool_input'] ?? [];

        return match ($approval->kind) {
            'permission' => ['hookSpecificOutput' => [
                'hookEventName' => 'PermissionRequest',
                'decision' => $allow
                    ? array_filter([
                        'behavior' => 'allow',
                        'updatedPermissions' => isset($answer['suggestion'], ($approval->payload['permission_suggestions'] ?? [])[$answer['suggestion']])
                            ? [$approval->payload['permission_suggestions'][$answer['suggestion']]]
                            : null,
                    ])
                    : ['behavior' => 'deny', 'message' => $message !== '' ? $message : 'O usuário negou pelo Cockpit.'],
            ]],
            'question' => ['hookSpecificOutput' => ! $allow
                ? ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => $message !== '' ? $message : 'O usuário não quis responder.']
                : [
                    'hookEventName' => 'PreToolUse',
                    'permissionDecision' => 'allow',
                    'updatedInput' => [
                        ...$toolInput,
                        'answers' => array_map(fn ($a) => is_array($a) ? implode(', ', $a) : (string) $a, $answer['answers'] ?? []),
                    ],
                ]],
            'plan' => ['hookSpecificOutput' => $allow
                    ? ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'allow', 'updatedInput' => $toolInput]
                    : ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => $message !== '' ? $message : 'O usuário rejeitou o plano pelo Cockpit.']],
        };
    }
}
