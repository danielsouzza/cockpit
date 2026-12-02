<?php

namespace App\Domain\Projects\Services;

use App\Domain\Projects\Provisioning\ComposeStack;
use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Start/stop a project's own `docker compose` stack from the dashboard —
 * same commands you'd run by hand in that project's folder, just a
 * click instead of a terminal. Works the same for a parent project or a
 * worktree instance; both are just `project.path`.
 */
class ProjectDockerService
{
    /**
     * O serviço web (o que tem label do Traefik) está rodando. Banco e
     * redis de pé com o app caído conta como parado — senão a barra só
     * ofereceria "Parar". Stack sem label do Traefik: qualquer container.
     */
    public function isRunning(Project $project): bool
    {
        $rows = $this->rows($project);
        $web = $rows->filter(fn ($c) => str_contains((string) ($c['Labels'] ?? ''), 'traefik.enable=true'));

        return ($web->isNotEmpty() ? $web : $rows)->contains(fn ($c) => ($c['State'] ?? '') === 'running');
    }

    /**
     * Pastas com algum container de compose rodando — uma chamada só pra
     * lista inteira de projetos (status "Parado" na sidebar).
     *
     * @return array<string, true>
     */
    public function runningPaths(): array
    {
        try {
            $result = Process::timeout(5)->run(SafeSubprocessEnv::wrap([
                'docker', 'ps', '--filter', 'label=com.docker.compose.project.working_dir',
                '--format', '{{.Label "com.docker.compose.project.working_dir"}}',
            ]));
        } catch (\Throwable) {
            return [];
        }

        if (! $result->successful()) {
            return [];
        }

        return array_fill_keys(array_map(fn ($p) => rtrim($p, '/'), array_filter(explode("\n", trim($result->output())))), true);
    }

    /**
     * `docker compose ps -a` cru. Compose antigo devolve um array JSON;
     * o novo, um objeto por linha.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(Project $project): Collection
    {
        $result = Process::path($project->path)
            ->timeout(20)
            ->run(SafeSubprocessEnv::wrap(['docker', 'compose', 'ps', '-a', '--format', 'json']));

        if (! $result->successful()) {
            return collect();
        }

        $output = trim($result->output());

        return collect(str_starts_with($output, '[')
            ? (json_decode($output, true) ?? [])
            : array_filter(array_map(fn ($line) => json_decode($line, true), explode("\n", $output))));
    }

    /**
     * Containers do compose do projeto (rodando ou não), pra aba Logs.
     *
     * @return array<int, array{service: string, name: string, state: string, status: string}>
     */
    public function containers(Project $project): array
    {
        return $this->rows($project)
            ->map(fn ($c) => [
                'service' => (string) ($c['Service'] ?? ''),
                'name' => (string) ($c['Name'] ?? ''),
                'state' => (string) ($c['State'] ?? ''),
                'status' => (string) ($c['Status'] ?? ''),
            ])
            ->filter(fn ($c) => $c['service'] !== '')
            ->sortBy('service')
            ->values()
            ->all();
    }

    /**
     * Últimas $tail linhas de log de um serviço (stdout+stderr do
     * container, como o `docker compose logs` mostra). Serviço que não
     * existe: o próprio compose recusa ("no such service").
     */
    public function logs(Project $project, string $service, int $tail): string
    {
        $result = Process::path($project->path)
            ->timeout(20)
            ->run(SafeSubprocessEnv::wrap(['docker', 'compose', 'logs', '--no-color', '--no-log-prefix', '--tail', (string) $tail, $service]));

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'docker compose logs falhou.');
        }

        return $result->output();
    }

    public function start(Project $project): void
    {
        $this->run($project, ['docker', 'compose', ...$this->appProfiles($project), 'up', '-d'], timeout: 120);
    }

    /**
     * Recria os containers pra pegarem o .env novo (env_file só é lido
     * na criação do container).
     */
    public function recreate(Project $project): void
    {
        $this->run($project, ['docker', 'compose', ...$this->appProfiles($project), 'up', '-d', '--force-recreate'], timeout: 300);
    }

    public function stop(Project $project): void
    {
        // Deliberately not `down` — down also removes the containers
        // (and, unscoped, would take the WHOLE stack including
        // whatever sibling services this project's compose file
        // defines). `stop` just stops them, `start` above brings the
        // same containers right back. `--profile *`: stop only touches
        // containers that exist, so enabling every profile is safe here
        // and also catches services started by hand with some profile.
        $this->run($project, ['docker', 'compose', '--profile', '*', 'stop'], timeout: 60);
    }

    /**
     * Some projects (food-rios) put `app` behind a compose profile
     * (`profiles: ["dev"]`). Without `--profile dev`, `up -d` answers
     * "no service selected" and `stop` silently does nothing. Enable the
     * app's first profile only — enabling all of them would also start
     * e.g. `app-prod` or standalone databases. No `app` and every
     * service behind a profile (e.g. `dev`/`prod`): the development one
     * (ComposeStack::pickProfile). Some service without a profile: none —
     * that one already starts.
     *
     * @return array<int, string>
     */
    private function appProfiles(Project $project): array
    {
        // Projeto criado pelo Cockpit já tem COMPOSE_PROFILES no .env.
        if (preg_match('/^COMPOSE_PROFILES=.+$/m', (string) @file_get_contents("{$project->path}/.env"))) {
            return [];
        }

        $result = Process::path($project->path)
            ->timeout(30)
            ->run(SafeSubprocessEnv::wrap(['docker', 'compose', '--profile', '*', 'config', '--format', 'json']));

        if (! $result->successful()) {
            return [];
        }

        $services = json_decode($result->output(), true)['services'] ?? [];
        $profile = $services['app']['profiles'][0] ?? null;

        // Sem `app` com profile, mas nada sobe sem profile (ex.: `dev` e
        // `prod`): liga o de desenvolvimento, como o provisionamento faz.
        if ($profile === null && $services !== [] && collect($services)->every(fn ($s) => ! empty($s['profiles']))) {
            $profile = ComposeStack::pickProfile(collect($services)->pluck('profiles')->flatten()->unique()->values()->all());
        }

        return $profile ? ['--profile', $profile] : [];
    }

    /**
     * @param  array<int, string>  $command
     */
    private function run(Project $project, array $command, int $timeout): void
    {
        $result = Process::path($project->path)
            ->timeout($timeout)
            ->run(SafeSubprocessEnv::wrap($command));

        if (! $result->successful()) {
            throw new RuntimeException('Comando falhou: '.implode(' ', $command)."\n".$result->errorOutput());
        }
    }
}
