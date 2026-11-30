<?php

namespace App\Domain\Services;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Support\Facades\Process;

/**
 * Registra no Cockpit containers de serviço que já existem — a infra fixa
 * das versões antigas (infra-mysql, infra-redis…). Nada é recriado: o
 * container e o volume continuam os mesmos, só passam a aparecer em
 * Serviços. Depois liga cada projeto aos serviços que o .env dele usa.
 */
class ServiceAdoption
{
    /** container => [tipo, nome no Cockpit] */
    public const LEGACY = [
        'infra-mysql' => ['mysql', 'mysql'],
        'infra-postgres' => ['postgres', 'postgres'],
        'infra-redis' => ['redis', 'redis'],
        'infra-mailhog' => ['mailhog', 'mailhog'],
        'infra-pma' => ['phpmyadmin', 'pma'],
        'infra-pgadmin' => ['pgadmin', 'pgadmin'],
    ];

    public function __construct(private ServiceManager $services, private ServiceDatabases $databases) {}

    /**
     * @return array{adopted: array<int, string>, linked: int}
     */
    public function run(): array
    {
        $states = $this->services->states();
        $adopted = [];

        foreach (self::LEGACY as $container => [$type, $name]) {
            if (! isset($states[$container]) || Service::where('container', $container)->exists()) {
                continue;
            }

            [$image, $hostPort] = $this->inspect($container, ServiceCatalog::get($type)['port'] ?? null);

            Service::create([
                'type' => $type,
                'name' => Service::where('name', $name)->exists() || Project::where('slug', $name)->exists() ? $container : $name,
                'version' => str_contains($image, ':') ? substr($image, strrpos($image, ':') + 1) : 'latest',
                'container' => $container,
                'host_port' => $hostPort,
                'credentials' => $this->legacyCredentials($type),
                'managed' => false,
            ]);
            $adopted[] = $container;
        }

        $this->importDatabases();

        return ['adopted' => $adopted, 'linked' => $this->linkProjects()];
    }

    /**
     * Bancos que já existem nos servidores adotados entram na lista (sem
     * senha — o Cockpit não sabe; a de cada projeto vem do .env dele).
     */
    private function importDatabases(): void
    {
        foreach (Service::where('managed', false)->get() as $service) {
            if (! isset($service->definition()['engine'])) {
                continue;
            }

            try {
                foreach ($this->databases->list($service) as $name) {
                    ServiceDatabase::firstOrCreate(['service_id' => $service->id, 'name' => $name], ['username' => '']);
                }
            } catch (\RuntimeException) {
                // servidor parado ou senha root diferente: segue sem a lista
            }
        }
    }

    /**
     * Liga projetos aos serviços que o .env deles aponta (DB_HOST,
     * REDIS_HOST, MAIL_HOST = container do serviço). Banco e usuário
     * entram como ServiceDatabase, com a senha que está no .env.
     */
    public function linkProjects(): int
    {
        $byContainer = Service::all()->keyBy('container');
        $linked = 0;

        foreach (Project::query()->userProjects()->get() as $project) {
            $env = self::parseEnv((string) @file_get_contents("{$project->path}/.env"));

            foreach (['DB_HOST', 'REDIS_HOST', 'MAIL_HOST'] as $key) {
                $service = $byContainer[$env[$key] ?? ''] ?? null;
                if ($service === null) {
                    continue;
                }

                $database = null;
                if ($key === 'DB_HOST' && ($env['DB_DATABASE'] ?? '') !== '') {
                    $database = ServiceDatabase::firstOrNew(['service_id' => $service->id, 'name' => $env['DB_DATABASE']]);
                    if (! $database->exists || $database->username === '') {
                        $database->fill(['username' => $env['DB_USERNAME'] ?? '', 'password' => $env['DB_PASSWORD'] ?? null])->save();
                    }
                }

                $this->services->link($project, $service, $database);
                $linked++;
            }
        }

        return $linked;
    }

    /**
     * KEY=value simples (aspas tiradas, comentários ignorados).
     *
     * @return array<string, string>
     */
    public static function parseEnv(string $content): array
    {
        preg_match_all('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/m', $content, $m, PREG_SET_ORDER);

        return collect($m)->mapWithKeys(fn ($x) => [$x[1] => trim($x[2], '"\'')])->all();
    }

    /**
     * @return array{0: string, 1: ?int} imagem e porta publicada no host
     */
    private function inspect(string $container, ?int $port): array
    {
        $out = trim(Process::timeout(20)->run(SafeSubprocessEnv::wrap([
            'docker', 'inspect', '--format', '{{.Config.Image}}|{{json .HostConfig.PortBindings}}', $container,
        ]))->output());

        [$image, $bindings] = array_pad(explode('|', $out, 2), 2, 'null');
        $hostPort = $port ? (json_decode($bindings, true)["{$port}/tcp"][0]['HostPort'] ?? null) : null;

        return [$image, $hostPort !== null ? (int) $hostPort : null];
    }

    /** @return array<string, string> */
    private function legacyCredentials(string $type): array
    {
        $legacy = config('cockpit.infra.legacy');

        return match ($type) {
            'mysql' => ['root_password' => (string) $legacy['mysql']],
            'postgres' => ['root_password' => (string) $legacy['postgres']],
            'pgadmin' => ['email' => (string) $legacy['pgadmin_email'], 'password' => (string) $legacy['pgadmin_password']],
            default => [],
        };
    }
}
