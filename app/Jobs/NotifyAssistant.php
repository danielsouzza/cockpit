<?php

namespace App\Jobs;

use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantCrons;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\DirectConversation;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Types a "[Cockpit] …" notice into the voice assistant's terminal so it
 * tells the user, out loud, that a project finished or is waiting on
 * them. It never boots the assistant up for a notice: with it closed, the
 * notice waits in FlushAssistantNotices until it opens.
 * Avisos que chegam juntos vão numa mensagem só (FlushAssistantNotices):
 * cada mensagem é um turno, que relê a conversa inteira dele.
 */
class NotifyAssistant implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** $notice: aviso pronto (ex.: limite de uso) no lugar do de status. */
    public function __construct(public int $agentSessionId, public string $status, public ?int $taskId = null, public ?string $notice = null) {}

    public function handle(AssistantWorkspace $assistant, SessionLiveness $liveness, ?DirectConversation $direct = null): void
    {
        $direct ??= app(DirectConversation::class);
        $agentSession = AgentSession::with('project.parent')->find($this->agentSessionId);
        $assistantProject = Project::query()->where('kind', Project::KIND_ASSISTANT)->first();
        $assistantSession = $assistantProject?->agentSessions()->latest('id')->first();

        // Assistente fechado: o aviso fica guardado e sai quando ele abrir
        // (FlushAssistantNotices) — antes, se perdia, com a tarefa já "done".
        if (! $agentSession || ! $assistantSession) {
            return;
        }

        $task = $this->taskId ? AssistantTask::find($this->taskId) : null;

        // Esperando o usuário ou conversa grande numa sessão que o Cockpit
        // não abriu (ex.: Claude no VSCode na pasta do projeto, que os hooks
        // globais também reportam): o usuário está nela, o assistente não
        // tem o que fazer, e cada aviso é um turno dele.
        if ($task === null && in_array($this->status, [AgentSession::STATUS_NEEDS_INPUT, 'context'], true) && ! $liveness->isLive($agentSession)) {
            return;
        }

        $text = match (true) {
            $this->notice !== null => "[Cockpit] {$this->notice}",
            $task !== null => self::taskMessage($task, $agentSession),
            default => self::message($agentSession, $this->status),
        };

        // O usuário está conversando direto com o chat deste projeto: o
        // assistente não fala dele agora (CheckDirectWait avisa se o chat
        // ficar esperando). O de esperar decisão se refaz na hora do aviso,
        // com os pedidos de então; os outros ficam guardados.
        if ($task === null && $direct->holds($agentSession)) {
            if ($this->status !== AgentSession::STATUS_NEEDS_INPUT) {
                $direct->hold($agentSession, $text);
            }

            return;
        }

        FlushAssistantNotices::add($text);
    }

    /** Resposta até este tamanho vai colada no aviso; maior, por get_task (fica na conversa dele). */
    public const INLINE = 2500;

    public static function message(AgentSession $agentSession, string $status): string
    {
        $where = self::where($agentSession->project);

        $pending = $status === AgentSession::STATUS_NEEDS_INPUT
            ? Approval::query()->pending()->where('project_id', $agentSession->project_id)->oldest('id')->get()
            : collect();

        if ($pending->isNotEmpty() && ApprovalRelay::enabled()) {
            $kinds = ['plan' => 'plano pra aprovar', 'permission' => 'permissão', 'question' => 'pergunta'];
            $list = $pending->map(fn (Approval $a) => "#{$a->id} (".($kinds[$a->kind] ?? 'decisão').')')->implode(', ');

            return "[Cockpit] O projeto {$where} está esperando o usuário: pedido {$list}, também no modal da tela dele. "
                .'Leia com pedidos_pendentes, conte ao usuário em poucas frases o que está sendo pedido e pergunte o que ele decide. '
                .'Responda com responder_pedido só quando ele mandar; nunca decida por ele.';
        }

        if ($pending->contains('kind', 'plan')) {
            return "[Cockpit] O plano do projeto {$where} está pronto pro usuário aprovar no Cockpit (abriu na tela dele). Avise em uma frase. Aprovado, o projeto executa sozinho e a tarefa volta pra você.";
        }

        if ($status === AgentSession::STATUS_NEEDS_INPUT) {
            return "[Cockpit] O projeto {$where} está esperando o usuário decidir (permissão, pergunta ou plano) — o pedido abriu na tela do Cockpit pra ele responder. Avise em uma frase. Você não responde por ele.";
        }

        $reply = Str::of((string) $agentSession->last_message)->squish()->limit(1500)->toString();

        return "[Cockpit] O projeto {$where} terminou."
            .($reply !== '' ? " Última resposta dele: «{$reply}»." : '')
            .' Conte ao usuário em uma frase o essencial.';
    }

    public static function taskMessage(AssistantTask $task, AgentSession $agentSession): string
    {
        $where = self::where($agentSession->project);
        $reply = trim((string) $task->reply);
        $size = mb_strlen($reply);

        $text = "[Cockpit] Tarefa #{$task->id} que você mandou pro projeto {$where} terminou.";

        $text .= match (true) {
            $size === 0 => ' Ele não deixou resposta em texto.',
            $size <= self::INLINE => " Resposta:\n«{$reply}»\n",
            default => " A resposta é grande ({$size} caracteres): leia com get_task({$task->id}) só o que precisa pra responder ao usuário (o resto fica guardado no Cockpit).",
        };

        // Cron que acompanhava esta tarefa: já não serve, e dispararia à toa.
        foreach (AssistantCrons::forTask($task->id) as $cron) {
            $text .= " O agendamento {$cron['id']} (".($cron['human'] ?? $cron['cron']).") acompanhava esta tarefa: apague com CronDelete {$cron['id']}.";
        }

        if (filled($task->next_step)) {
            return $text." Próximo passo que você combinou com o usuário: «{$task->next_step}»."
                .' Faça esse passo agora (se for mandar pra outro projeto, a instrução precisa ser completa e trazer o que ele precisa da resposta) e conte ao usuário em uma frase.';
        }

        return $text.' Conte ao usuário em uma frase o essencial.';
    }

    public static function where(Project $project): string
    {
        $name = $project->parent?->name ?? $project->name;

        return $project->is_worktree ? "{$name} (branch {$project->branch})" : $name;
    }
}
