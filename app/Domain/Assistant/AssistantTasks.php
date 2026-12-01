<?php

namespace App\Domain\Assistant;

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
 */
class AssistantTasks
{
    /** Tamanho de cada parte que get_task devolve (MCP tem teto de saída). */
    public const PART = 40000;

    public function create(Project $project, string $instruction, ?string $nextStep): AssistantTask
    {
        return AssistantTask::create([
            'project_id' => $project->id,
            'instruction' => $instruction,
            'next_step' => filled($nextStep) ? trim($nextStep) : null,
        ]);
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
            ->where('status', AssistantTask::STATUS_PENDING)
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
