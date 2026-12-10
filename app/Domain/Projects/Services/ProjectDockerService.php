<?php

namespace App\Domain\Projects\Services;

use App\Domain\Projects\Provisioning\ComposeStack;
use App\Models\Project;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    public function isRunning(Project $project, bool $strict = false): bool
    {
        $rows = $this->rows($project, $strict)
            ->reject(fn ($container) => stripos((string) ($container['Labels'] ?? ''), 'com.docker.compose.oneoff=true') !== false);
        $host = $project->previewHost();
        $preview = $rows->filter(fn ($container) => str_contains((string) ($container['Labels'] ?? ''), "Host(`{$host}`)"));
        $web = $rows->filter(fn ($container) => str_contains((string) ($container['Labels'] ?? ''), 'traefik.enable=true'));
        $app = $rows->whereIn('Service', ['app', 'web', 'laravel.test', 'frontend']);

        $primary = $preview->whenEmpty(fn () => $app)->whenEmpty(fn () => $web)->whenEmpty(fn () => $rows);

        return $primary->contains(fn ($container) => in_array($container['State'] ?? '', ['running', 'restarting', 'paused'], true));
    }

    public function previewReady(Project $project): bool
    {
        try {
            $status = Http::withHeaders(['Host' => $project->previewHost()])
                ->withoutRedirecting()->connectTimeout(1)->timeout(2)->head('http://traefik')->status();
        } catch (ConnectionException) {
            return false;
        }

        return $status < 500 && $status !== 404;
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
    private function rows(Project $project, bool $strict = false): Collection
    {
        $result = $this->composeProcess($project, ['docker', 'compose', 'ps', '-a', '--format', 'json'], 20);

        if (! $result->successful()) {
            $error = trim($result->errorOutput());
            if ($strict && ! str_contains($error, 'no configuration file provided')) {
                throw new RuntimeException($error ?: 'Não foi possível consultar o Docker.');
            }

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
        $result = $this->composeProcess($project, ['docker', 'compose', 'logs', '--no-color', '--no-log-prefix', '--tail', (string) $tail, $service], 20);

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'docker compose logs falhou.');
        }

        return $result->output();
    }

    public function start(Project $project): void
    {
        $compose = ['docker', 'compose', ...$this->appProfiles($project)];
        $up = [...$compose, 'up', '-d'];
        $result = $this->composeProcess($project, $up, 120);

        if ($result->successful()) {
            return;
        }

        if (preg_match('/failed to set up container networking:\s*network ([a-f0-9]{12,64}) not found\b/i', $result->errorOutput(), $match)) {
            $services = $this->servicesOnMissingNetwork($project, $match[1]);
            if ($services !== []) {
                Log::notice('Recriando containers parados vinculados a uma rede removida.', [
                    'project' => $project->slug,
                    'services' => $services,
                ]);
                $this->run($project, [...$compose, 'up', '--no-start', '--no-deps', '--force-recreate', ...$services], timeout: 120);
                $this->run($project, $up, timeout: 120);

                return;
            }
        }

        $this->checkResult($up, $result);
    }

    /** @return list<string> */
    private function servicesOnMissingNetwork(Project $project, string $networkId): array
    {
        $rows = $this->rows($project)
            ->reject(fn ($row) => stripos((string) ($row['Labels'] ?? ''), 'com.docker.compose.oneoff=true') !== false)
            ->groupBy('Service');

        // Compose recria o serviço inteiro. Só inclua serviços cujas
        // réplicas estão todas paradas e vinculadas ao ID removido.
        $candidates = $rows->filter(fn ($containers, $service) => preg_match(ComposeStack::SERVICE_NAME, (string) $service)
            && $containers->every(fn ($row) => in_array($row['State'] ?? '', ['created', 'exited'], true)
                && preg_match('/^[a-f0-9]{12,64}$/D', (string) ($row['ID'] ?? ''))));
        $ids = $candidates->flatten(1)->pluck('ID')->values()->all();
        if ($ids === []) {
            return [];
        }

        $inspect = $this->composeProcess($project, [
            'docker', 'inspect', '--type', 'container',
            '--format', '{"id":{{json .Id}},"state":{{json .State.Status}},"path":{{json (index .Config.Labels "com.docker.compose.project.working_dir")}},"networks":{{json .NetworkSettings.Networks}}}',
            ...$ids,
        ], 20);
        if (! $inspect->successful()) {
            return [];
        }

        $affected = [];
        $path = realpath($project->path) ?: rtrim($project->path, '/');
        foreach (explode("\n", trim($inspect->output())) as $line) {
            $container = json_decode($line, true);
            if (($container['path'] ?? null) !== $path || ! in_array($container['state'] ?? null, ['created', 'exited'], true)) {
                continue;
            }

            foreach ($container['networks'] ?? [] as $network) {
                if (str_starts_with($network['NetworkID'] ?? '', $networkId)) {
                    $affected[] = $container['id'];
                    break;
                }
            }
        }

        return $candidates
            ->filter(fn ($containers) => $containers->every(fn ($row) => collect($affected)
                ->contains(fn ($id) => str_starts_with($id, $row['ID']))))
            ->keys()->map(fn ($service) => (string) $service)->values()->all();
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

        $result = $this->composeProcess($project, ['docker', 'compose', '--profile', '*', 'config', '--format', 'json'], 30);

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
        $this->checkResult($command, $this->composeProcess($project, $command, $timeout));
    }

    /** @param array<int, string> $command */
    private function checkResult(array $command, ProcessResult $result): void
    {
        if (! $result->successful()) {
            throw new RuntimeException('Comando falhou: '.implode(' ', $command)."\n".$result->errorOutput());
        }
    }

    /** @param array<int, string> $command */
    private function composeProcess(Project $project, array $command, int $timeout): ProcessResult
    {
        // Symfony measures its timeout against wall time. A clock jump
        // can kill Compose before it finishes, leaving the stack halfway.
        return Process::path($project->path)->forever()->run([
            'timeout', '--verbose', '--kill-after=5s', "{$timeout}s",
            ...SafeSubprocessEnv::wrap($command),
        ]);
    }
}
