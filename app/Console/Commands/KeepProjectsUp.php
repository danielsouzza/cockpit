<?php

namespace App\Console\Commands;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

/**
 * Os composes dos projetos sobem com restart policy "no": quando o Docker
 * (a VM do OrbStack) reinicia, todos os containers saem juntos e não
 * voltam, e o Traefik dá 404 em todo preview. Aqui os containers
 * rodando dos projetos ganham "unless-stopped": voltam depois do reinício,
 * mas o que foi parado (botão Parar, `docker compose stop`) segue parado.
 *
 * Vale pra qualquer forma de subir (Subir, recriar, provisionamento,
 * worktree, compose à mão), sem mexer nos overrides. Só toca em container
 * cuja pasta do compose é a de um projeto do Cockpit ou fica dentro dela
 * (workspace com vários repos, cada um com seu compose).
 */
#[Signature('cockpit:keep-projects-up')]
#[Description('Containers rodando dos projetos ganham restart unless-stopped, para voltarem quando o Docker reiniciar.')]
class KeepProjectsUp extends Command
{
    private const KEEP = ['unless-stopped', 'always'];

    public function handle(): int
    {
        $paths = Project::query()->pluck('path')
            ->map(fn ($path) => rtrim((string) $path, '/'))
            ->filter()->values()->all();

        $ids = [];
        foreach ($this->lines(['docker', 'ps', '--filter', 'label=com.docker.compose.project.working_dir',
            '--format', '{{.ID}}'."\t".'{{.Label "com.docker.compose.project.working_dir"}}']) as [$id, $dir]) {
            if ($this->inProject(rtrim($dir, '/'), $paths)) {
                $ids[] = $id;
            }
        }

        if ($ids === []) {
            return self::SUCCESS;
        }

        $loose = [];
        foreach ($this->lines(['docker', 'inspect', '--format', '{{.Id}}'."\t".'{{.HostConfig.RestartPolicy.Name}}', ...$ids]) as [$id, $policy]) {
            if (! in_array($policy, self::KEEP, true)) {
                $loose[] = $id;
            }
        }

        if ($loose === []) {
            return self::SUCCESS;
        }

        $result = Process::timeout(20)->run(SafeSubprocessEnv::wrap(['docker', 'update', '--restart', 'unless-stopped', ...$loose]));
        if (! $result->successful()) {
            $this->warn(trim($result->errorOutput()) ?: 'docker update falhou.');

            return self::SUCCESS;
        }

        $this->info(count($loose).' container(s) passam a voltar quando o Docker reiniciar.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function inProject(string $dir, array $paths): bool
    {
        foreach ($paths as $path) {
            if ($dir === $path || str_starts_with($dir, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Saída do docker em pares "a<TAB>b"; Docker fora do ar = nada.
     *
     * @param  array<int, string>  $command
     * @return array<int, array{0: string, 1: string}>
     */
    private function lines(array $command): array
    {
        try {
            $result = Process::timeout(10)->run(SafeSubprocessEnv::wrap($command));
        } catch (\Throwable) {
            return [];
        }

        if (! $result->successful()) {
            return [];
        }

        $pairs = [];
        foreach (array_filter(explode("\n", trim($result->output()))) as $line) {
            [$a, $b] = array_pad(explode("\t", $line, 2), 2, '');
            if ($a !== '') {
                $pairs[] = [trim($a), trim($b)];
            }
        }

        return $pairs;
    }
}
