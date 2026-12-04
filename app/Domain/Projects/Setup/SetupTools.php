<?php

namespace App\Domain\Projects\Setup;

use App\Domain\Projects\Android\AndroidDeviceProfile;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Provisioning\ComposeStack;
use App\Domain\Projects\Provisioning\LocalFiles;
use App\Domain\Projects\Provisioning\NodeStack;
use App\Domain\Projects\Provisioning\ProvisionRun;
use App\Domain\Projects\Provisioning\StackDetector;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Domain\Projects\Services\ProjectEnvironment;
use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Domain\Services\ServiceCatalog;
use App\Domain\Services\ServiceDatabases;
use App\Domain\Services\ServiceManager;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * O que o Claude pode fazer num projeto pelo MCP `cockpit`
 * (agent-runner/src/mcp/cockpit.mjs → /api/setup/*). Mesmas peças do
 * "Novo espaço" (NodeStack, ComposeStack, serviços), aplicadas num
 * projeto já registrado. Só escreve arquivo local (override, .env fora
 * do git) — nunca arquivo versionado do projeto nem nada do Cockpit.
 */
class SetupTools
{
    private const OUTPUT_LIMIT = 6000;

    public function __construct(
        private ComposeStack $compose,
        private NodeStack $node,
        private AndroidStack $android,
        private ProjectDockerService $docker,
        private ProjectEnvironment $environment,
        private ServiceManager $services,
        private ServiceDatabases $databases,
    ) {}

    /** Projeto dono da pasta (cwd do `claude` pode ser subpasta). */
    public function resolve(string $path): Project
    {
        $path = rtrim($path, '/');

        $project = Project::all()
            ->filter(fn (Project $p) => $path === rtrim($p->path, '/') || str_starts_with($path, rtrim($p->path, '/').'/'))
            ->sortByDesc(fn (Project $p) => strlen($p->path))
            ->first();

        return $project ?? throw new RuntimeException("Nenhum projeto do Cockpit em {$path}.");
    }

    public function status(Project $project): array
    {
        $path = $project->path;
        $override = "{$path}/docker-compose.override.yml";
        $detected = StackDetector::detect($path);

        return [
            'project' => ['name' => $project->name, 'slug' => $project->slug, 'path' => $path, 'url' => "http://{$project->slug}.localhost"],
            'stack' => $project->stack,
            'detected' => [
                'laravel' => $detected['laravel'],
                'android' => $detected['android'],
                'compose_files' => ComposeStack::candidates($path),
                'node' => $detected['node'],
            ],
            'config' => [
                'compose_file' => $this->rootEnv($path, 'COMPOSE_FILE'),
                'compose_profiles' => $this->rootEnv($path, 'COMPOSE_PROFILES'),
                'override' => is_file($override) ? mb_substr((string) file_get_contents($override), 0, 4000) : null,
                'env_files' => $this->environment->files($project),
            ],
            'containers' => $this->docker->containers($project),
            'linked_services' => $project->services()->get()->map(fn (Service $s) => [
                'name' => $s->name, 'type' => $s->type, 'container' => $s->container,
                'database' => $s->pivot->service_database_id ? $s->databases()->find($s->pivot->service_database_id)?->name : null,
            ])->all(),
            'available_services' => $this->servicesList(),
            'installable_services' => collect(ServiceCatalog::forUi())->map(fn ($s) => ['type' => $s['type'], 'label' => $s['label'], 'category' => $s['category']])->values()->all(),
        ];
    }

    public function configureNode(Project $project, array $preset): string
    {
        $run = new ProvisionRun;
        $this->node->setup($run, $this->compose, $project->path, $project->slug, $preset, $preset['env'] ?? [], replace: true);
        $project->update(['stack' => null]);

        return $run->output();
    }

    /**
     * @param  array<string, array<string, string>>  $env
     * @param  array<int, string>  $connect
     */
    public function configureCompose(Project $project, string $file, string $web, int $port, array $env, array $connect = []): string
    {
        $run = new ProvisionRun;
        $this->compose->setup($run, $project->path, $project->slug, $file, $web, $port, $env, replace: true, connect: $connect);
        $project->update(['stack' => null]);

        return $run->output();
    }

    /**
     * Android nativo (AndroidStack): imagens do Cockpit (1ª vez demora),
     * override com build + emulador (só se a tela já foi definida). Não
     * sobe — quem chama faz `subir`.
     *
     * @param  array{module?: string, jdk?: int}  $overrides  corrige o detectado
     * @param  array{api: int, width: int, height: int, density: int}|null  $device  cria/troca o emulador (null = mantém o do projeto)
     */
    public function configureAndroid(Project $project, array $overrides = [], ?array $device = null): string
    {
        $detected = AndroidStack::detect($project->path)
            ?? throw new RuntimeException('Não parece Android nativo: precisa de settings.gradle(.kts) e um módulo com com.android.application (app React Native/Capacitor não conta).');

        $run = new ProvisionRun;
        if ($device !== null) {
            $project->android_device = $device;
        }

        $this->android->setup($run, $this->compose, $project->path, $project->slug, [...$detected, ...array_filter($overrides)], replace: true, device: AndroidDeviceProfile::for($project));
        $project->update(['stack' => AndroidStack::KEY, 'android_device' => $project->android_device]);

        return $run->output();
    }

    /**
     * Variáveis num .env do projeto (raiz ou subpasta). Arquivo
     * versionado é recusado; arquivo novo vai pro .git/info/exclude.
     *
     * @param  array<string, string>  $vars
     */
    public function setEnv(Project $project, string $file, array $vars): string
    {
        if (! preg_match('~^([\w-]+/)?\.env(\.[\w.-]+)?$~', $file) || preg_match('/\.(example|sample|dist|template)$/', $file)) {
            throw new RuntimeException('Arquivo precisa ser .env, .env.local, .env.development… (raiz ou uma subpasta).');
        }

        if (LocalFiles::tracked($project->path, $file)) {
            throw new RuntimeException("{$file} é versionado no git — o Cockpit não escreve em arquivo versionado. Use .env.local ou similar.");
        }

        $full = "{$project->path}/{$file}";
        if (! is_dir(dirname($full))) {
            throw new RuntimeException('Pasta '.dirname($file).' não existe.');
        }

        $content = is_file($full) ? (string) file_get_contents($full) : '';
        foreach ($vars as $key => $value) {
            if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key)) {
                throw new RuntimeException("Nome de variável inválido: {$key}");
            }
            $content = LocalFiles::setEnv($content, (string) $key, (string) $value);
        }
        file_put_contents($full, ltrim(rtrim($content, "\n")."\n", "\n"));

        $ignored = Process::path($project->path)->run(SafeSubprocessEnv::wrap(['git', 'check-ignore', '-q', '--', $file]))->successful();
        if (! $ignored) {
            LocalFiles::exclude($project->path, [$file]);
        }

        return "{$file}: ".implode(', ', array_keys($vars)).' gravadas. Containers só leem env_file ao serem criados — use recriar se o compose usa esse arquivo.';
    }

    /**
     * Banco do projeto num serviço do Cockpit (cria ou reaproveita) e
     * liga ao projeto. Devolve credenciais; não escreve no .env.
     */
    public function database(Project $project, ?string $service = null, ?string $engine = null, ?string $name = null): array
    {
        $candidates = Service::whereIn('type', ServiceCatalog::ofCategory('database'))->orderBy('id')->get()
            ->filter(fn (Service $s) => ($service === null || $s->name === $service)
                && ($engine === null || ($s->definition()['engine'] ?? null) === $engine));

        $target = $candidates->first() ?? throw new RuntimeException($service
            ? "Serviço de banco {$service} não existe."
            : 'Nenhum serviço de banco'.($engine ? " {$engine}" : '').' no Cockpit — instale um com instalar_servico (mysql, mariadb, postgres).');

        [$db, $created] = $this->databases->create($target, $name ?: $project->slug);
        $this->services->link($project, $target, $db);

        $def = $target->definition();
        $scheme = ($def['engine'] ?? 'mysql') === 'pgsql' ? 'postgresql' : 'mysql';

        return [
            'created' => $created,
            'service' => $target->name,
            'host' => $target->container,
            'port' => $def['port'],
            'database' => $db->name,
            'username' => $db->username,
            'password' => $db->password,
            'url' => "{$scheme}://{$db->username}:{$db->password}@{$target->container}:{$def['port']}/{$db->name}",
            'laravel_env' => $this->services->connectionEnv($target, $db),
            'note' => 'Host é o nome do container na rede proxy — o container do projeto precisa estar nessa rede (o override do Cockpit já liga o serviço web).',
        ];
    }

    /** Liga redis/mail existentes ao projeto e devolve as variáveis. */
    public function connectService(Project $project, string $name): array
    {
        $service = Service::where('name', $name)->first() ?? throw new RuntimeException("Serviço {$name} não existe.");
        $this->services->link($project, $service);

        return ['service' => $service->name, 'host' => $service->container, 'port' => $service->definition()['port'], 'laravel_env' => $this->services->connectionEnv($service)];
    }

    public function installService(string $type, ?string $name = null): array
    {
        $catalog = collect(ServiceCatalog::forUi())->keyBy('type');
        if (! $catalog->has($type)) {
            throw new RuntimeException("Tipo desconhecido: {$type}. Disponíveis: ".$catalog->keys()->implode(', '));
        }

        $name = $name ?: $this->freeName($type);
        $service = $this->services->create($type, $name);

        return ['name' => $service->name, 'type' => $service->type, 'container' => $service->container];
    }

    public function up(Project $project): array
    {
        return $this->compose($project, ['up', '-d', '--build', '--remove-orphans'], 1800);
    }

    public function stop(Project $project): array
    {
        return $this->compose($project, ['--profile', '*', 'stop'], 120);
    }

    public function recreate(Project $project): array
    {
        return $this->compose($project, ['up', '-d', '--build', '--force-recreate', '--remove-orphans'], 1800);
    }

    public function logs(Project $project, ?string $service, int $tail): string
    {
        $service ??= $this->webService($project) ?? throw new RuntimeException('Nenhum container — suba o projeto primeiro.');

        return $this->limit($this->docker->logs($project, $service, max(1, min($tail, 1000))));
    }

    public function exec(Project $project, ?string $service, string $command): array
    {
        $service ??= $this->webService($project) ?? throw new RuntimeException('Nenhum container — suba o projeto primeiro.');

        return $this->compose($project, ['exec', '-T', $service, 'sh', '-lc', $command], 900);
    }

    /** GET pelo Traefik, como o browser faria. */
    public function check(Project $project, string $uri = '/'): array
    {
        try {
            $response = Http::withHeaders(['Host' => "{$project->slug}.localhost"])->timeout(20)->get('http://traefik'.('/'.ltrim($uri, '/')));
            $body = trim(preg_replace('/\s+/', ' ', strip_tags($response->body())));

            return ['url' => "http://{$project->slug}.localhost".('/'.ltrim($uri, '/')), 'status' => $response->status(), 'body' => mb_substr($body, 0, 800)];
        } catch (Throwable $e) {
            return ['url' => "http://{$project->slug}.localhost", 'status' => null, 'error' => $e->getMessage()];
        }
    }

    private function compose(Project $project, array $args, int $timeout): array
    {
        $result = Process::path($project->path)->timeout($timeout)->run(SafeSubprocessEnv::wrap(['docker', 'compose', ...$args]));

        return [
            'ok' => $result->successful(),
            'exit_code' => $result->exitCode(),
            'output' => $this->limit(preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $result->output().$result->errorOutput())),
        ];
    }

    private function webService(Project $project): ?string
    {
        $containers = $this->docker->containers($project);

        return collect($containers)->firstWhere('service', NodeStack::SERVICE)['service']
            ?? collect($containers)->firstWhere('service', AndroidStack::BUILD_SERVICE)['service']
            ?? $containers[0]['service'] ?? null;
    }

    private function servicesList(): array
    {
        return Service::with('databases')->orderBy('name')->get()->map(fn (Service $s) => [
            'name' => $s->name,
            'type' => $s->type,
            'category' => $s->category(),
            'container' => $s->container,
            'engine' => $s->definition()['engine'] ?? null,
            'databases' => $s->databases->pluck('name')->all(),
        ])->all();
    }

    private function freeName(string $type): string
    {
        $base = preg_replace('/[^a-z0-9-]/', '', strtolower($type)) ?: 'svc';
        $name = $base;
        for ($i = 2; Service::where('name', $name)->exists() || Project::where('slug', $name)->exists(); $i++) {
            $name = "{$base}-{$i}";
        }

        return $name;
    }

    private function rootEnv(string $path, string $key): ?string
    {
        return preg_match('/^'.$key.'=(.*)$/m', (string) @file_get_contents("{$path}/.env"), $m) ? trim($m[1]) : null;
    }

    private function limit(string $text): string
    {
        return strlen($text) > self::OUTPUT_LIMIT ? '…'.substr($text, -self::OUTPUT_LIMIT) : $text;
    }
}
