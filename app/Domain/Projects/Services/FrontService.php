<?php

namespace App\Domain\Projects\Services;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\Project;
use RuntimeException;

/**
 * Criar e encerrar frente, o mesmo pela tela e pelo assistente: no espaço
 * monorepo, uma pasta com um worktree de cada repositório escolhido
 * (MonorepoInstanceService); num repositório comum, um worktree
 * (WorktreeInstanceService).
 */
class FrontService
{
    public function __construct(
        private readonly MonorepoService $monorepo,
        private readonly WorktreeInstanceService $worktrees,
        private readonly MonorepoInstanceService $monorepoFronts,
        private readonly DispatchSessionService $dispatcher,
    ) {}

    /**
     * @param  list<string>  $repos  só no monorepo
     *
     * @throws RuntimeException mensagem pra quem pediu
     */
    public function create(Project $project, ?string $name, array $repos = [], ?string $base = null, bool $existing = false): Project
    {
        return $this->monorepo->isMonorepo($project)
            ? $this->monorepoFronts->create($project, (string) $name, $repos)
            : $this->worktrees->create($project, $name, $base, $existing);
    }

    /**
     * Encerrado, fecha o `claude` da frente no runner: a pasta sumiu e o
     * processo ficaria aberto nela. Recusado (branch não mergeada), o chat
     * continua como estava.
     *
     * @throws RuntimeException sem $confirmed, com trabalho fora do padrão do remoto
     */
    public function destroy(Project $instance, bool $confirmed = false): void
    {
        $session = $instance->agentSessions()->latest('id')->first();

        $instance->is_worktree && $instance->parent && $this->monorepo->isMonorepo($instance->parent)
            ? $this->monorepoFronts->destroy($instance, $confirmed)
            : $this->worktrees->destroy($instance, $confirmed);

        if ($session) {
            $this->dispatcher->stop($session);
        }
    }
}
