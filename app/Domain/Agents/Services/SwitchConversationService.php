<?php

namespace App\Domain\Agents\Services;

use App\Models\AgentSession;
use App\Models\Project;

/**
 * Voltar numa conversa anterior da pasta ou começar uma nova (null), pela
 * tela ou pelo assistente. Grava na linha antes de reabrir: o hook só traz
 * o id no primeiro prompt, e qualquer reabertura antes disso (troca de
 * conta, plano aprovado, "Iniciar") voltaria pra conversa antiga. O
 * restart é o da troca de conta: o chat aberto continua conectado.
 */
class SwitchConversationService
{
    public function __construct(private readonly DispatchSessionService $dispatcher) {}

    /** false = o runner recusou ou está fora; a escolha fica gravada pro próximo "Iniciar". */
    public function switch(Project $project, ?string $claudeSessionId): bool
    {
        $agentSession = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        // Tamanho e última resposta eram da conversa anterior.
        $agentSession->update([
            'claude_session_id' => $claudeSessionId,
            'context_tokens' => null,
            'last_message' => null,
        ]);

        return $this->dispatcher->ensureSpawned($agentSession, restart: true) !== null;
    }
}
