<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * Pedidos do assistente a um projeto.
 *
 * A instrução vai embrulhada: o Claude do projeto roda o trabalho num
 * subagente em segundo plano (o terminal fica livre pro usuário) e, ao
 * terminar, responde com `[Cockpit #id concluída]` + o resultado inteiro.
 * Só o turno que traz essa marca conta como resposta da tarefa — o que o
 * usuário fizer no terminal enquanto isso não volta pro assistente.
 *
 * Modo plano (mode = "plan"): o projeto reabre com --permission-mode plan
 * (--resume, mesma conversa) e roda na sessão principal, sem subagente —
 * o ExitPlanMode tem que acontecer ali pra abrir o modal. Aprovado no
 * modal, o hook nega o ExitPlanMode ("aprovado, encerre o turno") e, no
 * fim desse turno, o projeto reabre no modo auto pra executar. O allow
 * direto sairia do plano pro modo padrão (as sessões não têm defaultMode)
 * e cada edição viraria um pedido no modal.
 */
class AssistantTasks
{
    /**
     * Tamanho de cada parte que get_task devolve. Pequeno de propósito: o
     * assistente lê só o que precisa, e cada parte lida fica na conversa
     * dele (relida a cada turno).
     */
    public const PART = 12000;

    /** Motivo que o hook devolve ao aprovar o plano de uma tarefa. */
    public const APPROVED_REASON = 'Plano aprovado pelo usuário no Cockpit. O Cockpit vai reabrir você no modo auto pra executar: encerre este turno agora, sem fazer mais nada e sem escrever a marca de concluída.';

    /** Status de tarefa aberta (o que `tarefas_abertas` lista e se pode fechar). */
    public const OPEN = [
        AssistantTask::STATUS_PENDING,
        AssistantTask::STATUS_QUEUED,
        AssistantTask::STATUS_PLANNING,
        AssistantTask::STATUS_APPROVED,
        AssistantTask::STATUS_EXECUTING,
    ];

    public function __construct(private readonly DispatchSessionService $dispatcher) {}

    /**
     * Fecha uma tarefa que o usuário não quer mais. Só no Cockpit: o
     * projeto não é interrompido. Plano fechado pode ser o que segurava a
     * fila daquele projeto: a próxima começa. false = já estava fechada.
     */
    public function close(AssistantTask $task): bool
    {
        if (! in_array($task->status, self::OPEN, true)) {
            return false;
        }

        $task->update(['status' => AssistantTask::STATUS_CANCELLED, 'finished_at' => now()]);

        // A fila de planos anda já, se o projeto estiver parado. No meio de
        // um turno, a próxima abriria reiniciando o terminal e cortando o
        // trabalho: anda no fim do turno (IngestAgentEventService).
        $session = $task->project?->agentSessions()->latest('id')->first();
        $busy = in_array($session?->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true);

        if ($task->mode === AssistantTask::MODE_PLAN && $task->project && ! $busy) {
            $this->advance($task->project);
        }

        return true;
    }

    public function create(Project $project, string $instruction, ?string $nextStep, ?string $mode = null, string $status = AssistantTask::STATUS_PENDING): AssistantTask
    {
        return AssistantTask::create([
            'project_id' => $project->id,
            'instruction' => $instruction,
            'next_step' => filled($nextStep) ? trim($nextStep) : null,
            'mode' => $mode,
            'status' => $status,
        ]);
    }

    /** Pedido de plano: só planeja e apresenta com ExitPlanMode; a execução vem depois de aprovado. */
    public function planPrompt(AssistantTask $task): string
    {
        $done = self::done($task);

        return "{$task->marker()} Tarefa pedida pelo assistente do Cockpit, em modo plano. "
            .'Investigue o que precisar e apresente o plano com ExitPlanMode: o usuário aprova ou comenta pelo Cockpit. '
            .'Trabalhe aqui mesmo, sem subagente, pra o plano chegar até ele. '
            ."Quando a execução terminar, a sua resposta final tem que começar com {$done} "
            .'e trazer o resultado completo: o assistente repassa isso adiante. '
            ."Pedidos do usuário no meio do caminho não fazem parte desta tarefa.\n\n"
            ."Tarefa:\n{$task->instruction}";
    }

    /** Depois do plano aprovado, já no modo auto. */
    public function executePrompt(AssistantTask $task): string
    {
        $done = self::done($task);

        return "{$task->marker()} Plano aprovado pelo usuário. Execute agora o plano que você apresentou, aqui mesmo, sem subagente. "
            ."Ao terminar, a sua resposta final tem que começar com {$done} e trazer o resultado completo.";
    }

    /** Reabre o projeto em modo plano e manda o pedido. false = terminal não abriu. */
    public function startPlanning(AssistantTask $task): bool
    {
        if (! $this->dispatcher->deliver($this->sessionOf($task->project), $this->planPrompt($task), restart: true, permissionMode: 'plan')) {
            return false;
        }

        $task->update(['status' => AssistantTask::STATUS_PLANNING]);

        return true;
    }

    /** Plano aprovado e turno encerrado: reabre no auto e manda executar. */
    public function startExecuting(AssistantTask $task): bool
    {
        if (! $this->dispatcher->deliver($this->sessionOf($task->project), $this->executePrompt($task), restart: true, permissionMode: 'auto')) {
            return false;
        }

        $task->update(['status' => AssistantTask::STATUS_EXECUTING]);

        return true;
    }

    /**
     * Fim de turno do projeto: plano aprovado vai executar; senão, a
     * próxima tarefa de plano na fila começa — uma de cada vez.
     */
    public function advance(Project $project): void
    {
        $tasks = AssistantTask::query()->where('project_id', $project->id)->where('mode', AssistantTask::MODE_PLAN);

        if ($approved = (clone $tasks)->where('status', AssistantTask::STATUS_APPROVED)->oldest('id')->first()) {
            $this->startExecuting($approved);

            return;
        }

        if ((clone $tasks)->whereIn('status', [AssistantTask::STATUS_PLANNING, AssistantTask::STATUS_EXECUTING])->exists()) {
            return;
        }

        if ($queued = (clone $tasks)->where('status', AssistantTask::STATUS_QUEUED)->oldest('id')->first()) {
            $this->startPlanning($queued);
        }
    }

    /**
     * Tarefa direta ainda rodando: o projeto a toca num subagente em segundo
     * plano, então o turno principal termina logo (awaiting_review) com o
     * trabalho em andamento. Reiniciar o terminal mata o subagente.
     */
    public static function openDirectTask(Project $project): ?AssistantTask
    {
        // Pendente é só tarefa direta: as de plano andam por queued → planning → approved → executing.
        return AssistantTask::query()->where('project_id', $project->id)->where('status', AssistantTask::STATUS_PENDING)->latest('id')->first();
    }

    /** A tarefa cujo plano está no modal agora (no máximo uma por projeto). */
    public function planningTask(Project $project): ?AssistantTask
    {
        return AssistantTask::query()
            ->where('project_id', $project->id)
            ->where('mode', AssistantTask::MODE_PLAN)
            ->where('status', AssistantTask::STATUS_PLANNING)
            ->latest('id')
            ->first();
    }

    private function sessionOf(Project $project): AgentSession
    {
        return $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    }

    public static function done(AssistantTask $task): string
    {
        return "[Cockpit #{$task->id} concluída]";
    }

    /** O texto que de fato vai pro terminal do projeto. */
    public function prompt(AssistantTask $task): string
    {
        $done = self::done($task);

        return "{$task->marker()} Tarefa pedida pelo assistente do Cockpit. "
            .'Rode-a inteira num subagente em segundo plano (ferramenta Agent/Task com run_in_background), '
            .'pra este terminal continuar livre pro usuário; não fique esperando o subagente. '
            ."Quando ele terminar, a sua resposta final tem que começar com {$done} "
            .'e trazer o resultado completo do subagente, sem resumir: o assistente repassa isso adiante. '
            ."Pedidos do usuário no meio do caminho não fazem parte desta tarefa.\n\n"
            ."Tarefa:\n{$task->instruction}";
    }

    /**
     * Fim de turno do projeto: as tarefas pendentes cuja marca de
     * concluída aparece na resposta viram done, com o texto depois dela.
     *
     * @return Collection<int, AssistantTask>
     */
    public function complete(Project $project, ?string $lastMessage): Collection
    {
        if ($lastMessage === null || ! str_contains($lastMessage, '[Cockpit #')) {
            return collect();
        }

        return AssistantTask::query()
            ->where('project_id', $project->id)
            // Aprovado ainda não executou: marca escrita agora não vale.
            ->whereIn('status', AssistantTask::ANSWERABLE)
            ->get()
            ->filter(fn (AssistantTask $task) => str_contains($lastMessage, self::done($task)))
            ->each(function (AssistantTask $task) use ($lastMessage) {
                $reply = trim(substr($lastMessage, strpos($lastMessage, self::done($task)) + strlen(self::done($task))));

                $task->update([
                    'status' => AssistantTask::STATUS_DONE,
                    'reply' => $reply,
                    'finished_at' => now(),
                ]);
            })
            ->values();
    }
}
