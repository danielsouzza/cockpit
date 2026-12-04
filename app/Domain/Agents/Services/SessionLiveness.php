<?php

namespace App\Domain\Agents\Services;

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantCrons;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Status vem dos hooks, mas o hook de fim (SessionEnd) não roda quando o
 * `claude` morre na marra — container do agent-runner recriado, pty
 * morto, etc. Sem isso a frente ficava "Em execução" pra sempre.
 *
 * Duas pontas: agent-runner avisa quando um processo sai (markExited),
 * e reconcile() confere as sessões ainda ativas contra a lista de
 * processos vivos dele — pega o que o aviso perdeu (runner caiu junto).
 */
class SessionLiveness
{
    public function markExited(AgentSession $agentSession): void
    {
        if ($agentSession->status === AgentSession::STATUS_IDLE) {
            return;
        }

        $agentSession->update(['status' => AgentSession::STATUS_IDLE, 'finished_at' => now()]);

        AgentSessionUpdated::broadcastFor($agentSession->fresh('project'));
    }

    /**
     * Só sessões que o agent-runner subiu (transcript_path preenchido no
     * spawn) — de outras ele não sabe nada.
     */
    public function reconcile(): void
    {
        $active = AgentSession::query()
            ->where('status', '!=', AgentSession::STATUS_IDLE)
            ->whereNotNull('transcript_path')
            ->get();

        if ($active->isEmpty()) {
            return;
        }

        $live = $this->liveIds();

        if ($live === null) {
            return;
        }

        $active
            ->reject(fn (AgentSession $session) => in_array((string) $session->id, $live, true))
            ->each(function (AgentSession $session) {
                $session->update([
                    'status' => AgentSession::STATUS_IDLE,
                    'finished_at' => $session->finished_at ?? now(),
                ]);
                // O processo morreu esperando o usuário: o hook que esperava
                // o pedido morreu junto. Pendente pra sempre, travava o
                // projeto (send_instruction, teclar e modo recusam).
                app(Approvals::class)->cancelForSession($session);
                // Sem isso a tela (dock, painel) seguia mostrando "rodando".
                AgentSessionUpdated::broadcastFor($session->load('project'));
                // Assistente morto: os crons dele morreram junto.
                if ($session->loadMissing('project')->project?->isAssistant()) {
                    AssistantCrons::clear();
                }
            });
    }

    public function isLive(AgentSession $agentSession): bool
    {
        return in_array((string) $agentSession->id, $this->liveIds() ?? [], true);
    }

    /**
     * null = não deu pra saber (resposta inesperada) — não mexe em nada.
     * Runner fora do ar = nenhum `claude` rodando, então lista vazia.
     *
     * @return array<int, string>|null
     */
    private function liveIds(): ?array
    {
        try {
            $response = Http::withToken(config('cockpit.hook_token'))
                ->connectTimeout(1)
                ->timeout(2)
                ->get(config('cockpit.agent_runner_url').'/sessions');
        } catch (ConnectionException) {
            return [];
        } catch (Throwable) {
            return null;
        }

        $live = $response->successful() ? $response->json('live') : null;

        return is_array($live) ? array_map('strval', $live) : null;
    }
}
