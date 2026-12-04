<?php

namespace App\Jobs;

use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\DirectConversation;
use App\Events\ApprovalChanged;
use App\Events\AssistantReplied;
use App\Events\DirectChatWaiting;
use App\Models\AgentSession;
use App\Models\Approval;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Agendada quando o chat de um projeto, em conversa direta, começa a
 * esperar o usuário (DirectConversation::statusChanged). Se a mesma espera
 * continua depois do prazo, avisa uma vez e encerra a conversa direta:
 *  - esperando decisão: aviso ao assistente (com os guardados), e o pedido
 *    com botões vai pros canais;
 *  - só terminou: frase pronta, sem IA, se ligada em Configurações. Os
 *    guardados, se houver, vão ao assistente como avisos normais.
 * Respondeu antes (prompt novo, pedido respondido): a espera mudou, nada.
 */
class CheckDirectWait implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** $stamp: "status@timestamp" da espera que agendou esta conferência. */
    public function __construct(public int $agentSessionId, public string $stamp) {}

    public function handle(DirectConversation $direct, SessionLiveness $liveness): void
    {
        $session = AgentSession::with('project.parent')->find($this->agentSessionId);

        if (! $session || $session->direct_at === null || DirectConversation::currentWait($session) !== $this->stamp) {
            return;
        }

        [$status, $since] = explode('@', $this->stamp);

        // A tela marca "visto" (awaiting_review → idle) quando o usuário
        // olha o chat terminar; isso não é resposta. Esperando decisão, só
        // vale se ainda estiver esperando.
        $still = $status === AgentSession::STATUS_NEEDS_INPUT
            ? $session->status === AgentSession::STATUS_NEEDS_INPUT
            : in_array($session->status, [AgentSession::STATUS_AWAITING_REVIEW, AgentSession::STATUS_IDLE], true);

        if (! $still || now()->lt(Carbon::createFromTimestamp((int) $since)->addMinutes(DirectConversation::minutes())) || ! $liveness->isLive($session)) {
            return;
        }

        $held = $direct->pull($session);
        DirectConversation::endWait($session);
        $session->update(['direct_at' => null]);

        if ($status === AgentSession::STATUS_NEEDS_INPUT) {
            FlushAssistantNotices::add(self::reminder($session, $held));

            // O pedido com botões que ficou segurado (SendApprovalToChannels).
            Approval::query()->pending()->where('project_id', $session->project_id)->oldest('id')->get()
                ->each(fn (Approval $approval) => ApprovalChanged::dispatch($approval));

            return;
        }

        foreach ($held as $notice) {
            FlushAssistantNotices::add($notice);
        }

        if (DirectConversation::remindFinished()) {
            $text = 'O chat do projeto '.NotifyAssistant::where($session->project).' terminou e está esperando você há '.DirectConversation::minutes().' min.';
            AssistantReplied::dispatch($text, '[Cockpit]');
            DirectChatWaiting::broadcastFor($session->project, $text);
        }
    }

    /** @param  array<int, string>  $held */
    public static function reminder(AgentSession $session, array $held): string
    {
        $minutes = DirectConversation::minutes();
        $text = '[Cockpit] O usuário conversava direto com o chat do projeto '.NotifyAssistant::where($session->project)." e não responde há {$minutes} min. "
            .self::strip(NotifyAssistant::message($session, AgentSession::STATUS_NEEDS_INPUT));

        if ($held !== []) {
            $text .= ' Enquanto isso: '.implode(' ', array_map(self::strip(...), $held));
        }

        return $text;
    }

    private static function strip(string $notice): string
    {
        return preg_replace('/^\[Cockpit\]\s*/', '', $notice);
    }
}
