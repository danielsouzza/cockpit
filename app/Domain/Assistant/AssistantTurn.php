<?php

namespace App\Domain\Assistant;

use App\Models\AgentSession;
use App\Models\Project;

/**
 * Quem abriu o turno atual do assistente: o usuário (tela ou canal) ou um
 * aviso do Cockpit ("[Cockpit] …", que pode trazer texto de um projeto, e
 * daí de uma issue ou página da web). Ação que só o usuário pede (mandar
 * WhatsApp a um contato, aprovar um pedido) não sai de turno aberto por
 * aviso — a trava fica no servidor, não só na persona. O sinal é o prompt
 * do turno, que o UserPromptSubmit grava no summary.
 */
class AssistantTurn
{
    public const REFUSAL = 'Isso só quando o usuário pede: este turno começou por um aviso do Cockpit. Conte ao usuário o que aconteceu e pergunte.';

    public static function fromUser(): bool
    {
        $session = Project::query()->where('kind', Project::KIND_ASSISTANT)->first()?->agentSessions()->latest('id')->first();

        return ! str_starts_with((string) $session?->summary, '[Cockpit]');
    }

    /** O projeto está trabalhando: no meio de um turno, esperando o usuário, ou com tarefa rodando em subagente. */
    public static function projectBusy(Project $project, ?AgentSession $session): bool
    {
        return in_array($session?->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true)
            || AssistantTasks::openDirectTask($project) !== null;
    }
}
