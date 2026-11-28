<?php

namespace App\Domain\Services;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Ciclo de vida dos containers de serviço. Um `docker run` por serviço
 * (sem compose): nome `cockpit-{name}`, rede da infra, volume nomeado
 * `cockpit-svc-{name}`, restart unless-stopped. Segredos vão por
 * `--env-file /dev/stdin`, nunca no argv.
 *
 * Serviço adotado (managed = false, ex. infra-mysql de uma instalação
 * antiga): o Cockpit liga/desliga e cria bancos, mas não recria nem
 * apaga o container.
 */
class ServiceManager
{
    public const NAME = '/^[a-z][a-z0-9-]{1,30}$/';

    public function create(string $type, string $name, ?string $version = null, ?int $hostPort = null): Service
    {
        $definition = ServiceCatalog::get($type);

        if ($definition['adoptOnly'] ?? false) {
            throw new RuntimeException("{$definition['label']} não pode ser instalado, só adotado.");
        }

        $name = Str::lower($name);
        $this->assertNameAvailable($name);

        $service = Service::create([
            'type' => $type,
            'name' => $name,
            'version' => $version ?? $definition['versions'][0],
            'container' => "cockpit-{$name}",
            'host_port' => $hostPort,
            'credentials' => ServiceCatalog::generateCredentials($type),
            'managed' => true,
        ]);

        try {
            $this->run($service);
        } catch (RuntimeException $e) {
            $service->delete();

            throw $e;
        }

        return $service;
    }

    /**
     * Recria o container (mesmo volume → mesmos dados). Usado no create
     * e ao trocar versão/porta.
     */
    public function run(Service $service): void
    {
        if (! $service->managed) {
            throw new RuntimeException('Serviço adotado — o Cockpit não recria esse container.');
        }

        $definition = $service->definition();
        $network = config('cockpit.infra.network');

        $this->docker(['rm', '-f', $service->container], allowFailure: true);

        $command = [
            'run', '-d',
            '--name', $service->container,
            '--restart', 'unless-stopped',
            '--network', $network,
            '--label', "cockpit.service={$service->name}",
            '--label', "cockpit.service.type={$service->type}",
            '--env-file', '/dev/stdin',
        ];

        if (isset($definition['volume'])) {
            $command = [...$command, '-v', "cockpit-svc-{$service->name}:{$definition['volume']}"];
        }

        if ($service->host_port && isset($definition['port'])) {
            $command = [...$command, '-p', "127.0.0.1:{$service->host_port}:{$definition['port']}"];
        }

        if (isset($definition['ui'])) {
            $router = "cockpit-svc-{$service->name}";
            $command = [
                ...$command,
                '--label', 'traefik.enable=true',
                '--label', "traefik.http.routers.{$router}.rule=Host(`{$service->name}.localhost`)",
                '--label', "traefik.http.services.{$router}.loadbalancer.server.port={$definition['ui']}",
                '--label', "traefik.docker.network={$network}",
            ];
        }

        $env = isset($definition['env']) ? ($definition['env'])($service->credentials ?? []) : [];
        $input = implode("\n", array_map(fn ($k, $v) => "{$k}={$v}", array_keys($env), $env))."\n";

        $this->docker([...$command, "{$definition['image']}:{$service->version}"], input: $input, timeout: 600);
    }

    public function start(Service $service): void
    {
        $this->docker(['start', $service->container]);
    }

    public function stop(Service $service): void
    {
        $this->docker(['stop', $service->container], timeout: 60);
    }

    public function restart(Service $service): void
    {
        $this->docker(['restart', $service->container], timeout: 60);
    }

    /**
     * Gerenciado: remove container (e o volume, se pedido). Adotado: só
     * sai do Cockpit, o container fica como está.
     */
    public function remove(Service $service, bool $deleteData = false): void
    {
        if ($service->managed) {
            $this->docker(['rm', '-f', $service->container], allowFailure: true);

            if ($deleteData && isset($service->definition()['volume'])) {
                $this->docker(['volume', 'rm', "cockpit-svc-{$service->name}"], allowFailure: true);
            }
        }

        $service->delete();
    }

    /**
     * Estado de cada container numa chamada só.
     *
     * @return array<string, array{state: string, status: string}> por nome de container
     */
    public function states(): array
    {
        $result = Process::timeout(20)->run(SafeSubprocessEnv::wrap(['docker', 'ps', '-a', '--format', '{{.Names}}\t{{.State}}\t{{.Status}}']));

        return collect(preg_split('/\R/', trim($result->output())))
            ->filter()
            ->mapWithKeys(function ($line) {
                [$name, $state, $status] = array_pad(explode("\t", $line), 3, '');

                return [$name => ['state' => $state, 'status' => $status]];
            })
            ->all();
    }

    public function logs(Service $service, int $tail = 300): string
    {
        $result = Process::timeout(20)->run(SafeSubprocessEnv::wrap(['docker', 'logs', '--tail', (string) $tail, $service->container]));

        // docker logs manda o stderr do container no stderr.
        return $result->output().$result->errorOutput();
    }

    public function url(Service $service): ?string
    {
        if (! isset($service->definition()['ui'])) {
            return null;
        }

        // Adotados (pma, pgadmin, mailhog) mantêm o nome = host antigo no Traefik.
        return "http://{$service->name}.localhost";
    }

    /**
     * Variáveis (padrão Laravel) que um projeto ligado a este serviço usa.
     *
     * @return array<string, string>
     */
    public function connectionEnv(Service $service, ?ServiceDatabase $database = null): array
    {
        $definition = $service->definition();

        return match ($definition['category']) {
            'database' => [
                'DB_CONNECTION' => $definition['connection'],
                'DB_HOST' => $service->container,
                'DB_PORT' => (string) $definition['port'],
                'DB_DATABASE' => $database?->name ?? '',
                'DB_USERNAME' => $database?->username ?? '',
                'DB_PASSWORD' => $database?->password ?? '',
            ],
            'cache' => [
                'REDIS_HOST' => $service->container,
                'REDIS_PORT' => (string) $definition['port'],
                'REDIS_PASSWORD' => 'null',
            ],
            'mail' => [
                'MAIL_MAILER' => 'smtp',
                'MAIL_HOST' => $service->container,
                'MAIL_PORT' => (string) $definition['port'],
            ],
            default => [],
        };
    }

    public function link(Project $project, Service $service, ?ServiceDatabase $database = null): void
    {
        $project->services()->syncWithoutDetaching([$service->id => ['service_database_id' => $database?->id]]);
    }

    private function assertNameAvailable(string $name): void
    {
        if (! preg_match(self::NAME, $name)) {
            throw new RuntimeException('Nome: letras minúsculas, números e hífen (2–31), começando com letra.');
        }

        if (Service::where('name', $name)->exists() || Project::where('slug', $name)->exists()) {
            throw new RuntimeException("\"{$name}\" já é usado por outro serviço ou projeto ({$name}.localhost).");
        }

        if (isset($this->states()["cockpit-{$name}"])) {
            throw new RuntimeException("Já existe um container cockpit-{$name}.");
        }
    }

    /**
     * @param  array<int, string>  $args
     */
    private function docker(array $args, ?string $input = null, int $timeout = 60, bool $allowFailure = false): string
    {
        $result = Process::timeout($timeout)
            ->when($input !== null, fn ($p) => $p->input($input))
            ->run(SafeSubprocessEnv::wrap(['docker', ...$args]));

        if (! $result->successful() && ! $allowFailure) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'docker '.$args[0].' falhou.');
        }

        return $result->output();
    }
}
