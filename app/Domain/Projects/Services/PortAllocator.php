<?php

namespace App\Domain\Projects\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Porta do Vite (mesmo número host ↔ container, ver
 * WorktreeInstanceService::writeOverride). Faixas separadas: instâncias
 * de worktree em 5180–5199, projetos novos (template/clone) em 5200–5299.
 *
 * Livre = fora do banco E não publicada por nenhum container rodando —
 * só o banco não basta: órfãos de criações que falharam, ou projeto que
 * o Cockpit nem conhece, seguram porta na faixa e `docker compose up`
 * falha com "port is already allocated".
 */
class PortAllocator
{
    public const INSTANCES = [5180, 5199];

    public const PROJECTS = [5200, 5299];

    /**
     * @param  array{0: int, 1: int}  $range
     * @param  array<int, int>  $reserved  portas já prometidas fora da tabela projects
     */
    public function allocate(array $range, array $reserved = []): int
    {
        $used = array_map('intval', array_merge(
            Project::query()->whereNotNull('vite_port')->pluck('vite_port')->all(),
            $this->publishedDockerPorts(),
            $reserved,
        ));

        for ($port = $range[0]; $port <= $range[1]; $port++) {
            if (! in_array($port, $used, true)) {
                return $port;
            }
        }

        throw new RuntimeException("Sem portas livres na faixa {$range[0]}-{$range[1]}.");
    }

    /**
     * @return array<int, int> host ports published by running containers
     */
    private function publishedDockerPorts(): array
    {
        $result = Process::run(SafeSubprocessEnv::wrap(['docker', 'ps', '--format', '{{.Ports}}']));

        // "0.0.0.0:5183->5183/tcp, [::]:5183->5183/tcp"
        preg_match_all('/:(\d+)->/', $result->output(), $matches);

        return array_values(array_unique(array_map('intval', $matches[1])));
    }
}
