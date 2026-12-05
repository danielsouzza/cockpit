<?php

namespace App\Jobs;

use App\Domain\Agents\Services\OpenCodeDispatch;
use App\Models\AssistantTask;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

class CollectOpenCodeTask implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $taskId, public string $messageId, public int $deadline) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->setTimestamp($this->deadline + 90);
    }

    public function handle(OpenCodeDispatch $openCode): void
    {
        $task = AssistantTask::with('project')->find($this->taskId);
        if (! $task || ! $task->project || $task->status !== AssistantTask::STATUS_PENDING) {
            return;
        }

        $result = $openCode->result($task, $this->messageId);
        $status = $result['status'] ?? null;
        if (! in_array($status, ['done', 'failed'], true) && now()->timestamp < $this->deadline) {
            $this->release(10);

            return;
        }

        $complete = $status === 'done';
        $reply = $complete ? $result['reply'] : ($result['message'] ?? 'O OpenCode não concluiu a tarefa dentro do prazo de acompanhamento.');

        $updated = AssistantTask::query()->whereKey($task->id)->where('status', AssistantTask::STATUS_PENDING)->update([
            'status' => $complete ? AssistantTask::STATUS_DONE : AssistantTask::STATUS_CANCELLED,
            'reply' => $reply,
            'finished_at' => now(),
        ]);
        if ($updated === 0) {
            return;
        }

        $notice = $complete
            ? "Tarefa #{$task->id} em {$task->project->name} concluída pelo OpenCode. "
                .(mb_strlen($reply) <= NotifyAssistant::INLINE ? "Resposta: {$reply}" : "Leia a resposta com get_task({$task->id}).")
                .($task->next_step ? " Próximo passo combinado: «{$task->next_step}»." : '')
            : "O OpenCode não concluiu a tarefa #{$task->id} em {$task->project->name}. ".Str::limit($reply, 500);

        FlushAssistantNotices::add("[Cockpit] {$notice}");
    }
}
