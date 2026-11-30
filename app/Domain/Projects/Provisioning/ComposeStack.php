<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Qualquer projeto que já vem com docker compose (Node, Ticketz, …) —
 * o modelo do Dokploy: o usuário diz QUAL compose, QUAL serviço é a
 * entrada (+ porta interna) e as variáveis locais; o Cockpit aplica
 * tudo por cima, sem tocar em arquivo versionado:
 *
 * - docker-compose.override.yml: tira portas publicadas no host (nada
 *   de brigar por 3000/8080), liga a entrada no Traefik
 *   ({slug}.localhost, rede proxy) e injeta as variáveis;
 * - .env da raiz: COMPOSE_FILE (compose com nome fora do padrão +
 *   override) e COMPOSE_PROFILES — o compose lê sozinho, então todo
 *   `docker compose` depois (Cockpit, worktree, terminal) sai igual;
 * - os dois no .git/info/exclude.
 *
 * Banco/redis do próprio compose continuam ligados — sem conhecer o
 * projeto não dá pra trocar pela infra compartilhada (isso é o
 * LaravelStack).
 */
class ComposeStack
{
    /** Nomes que o compose acha sozinho (sem COMPOSE_FILE). */
    public const DEFAULT_FILES = ['compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml'];

    private const OVERRIDE = 'docker-compose.override.yml';

    /** Nome de serviço do compose (validação de input). */
    public const SERVICE_NAME = '/^[a-zA-Z0-9][\w.-]*$/';

    /** Placeholder nas variáveis sugeridas/salvas → {slug}.localhost. */
    public const HOST = '{host}';

    /**
     * Arquivos compose na raiz do repo, o mais provável pra rodar local
     * primeiro: nome padrão, depois *local*, *dev*; prod/deploy por último.
     *
     * @return array<int, string>
     */
    public static function candidates(string $dir): array
    {
        $files = array_map('basename', glob("{$dir}/*.{yml,yaml}", GLOB_BRACE) ?: []);
        $files = array_values(array_filter($files, fn ($f) => preg_match('/(^|[-_.])compose([-_.]|$)|^compose\./i', $f)
            && ! str_contains($f, '.override.') && $f !== self::OVERRIDE));

        $rank = function (string $f): int {
            $name = strtolower($f);

            return match (true) {
                in_array($f, self::DEFAULT_FILES, true) => 0,
                str_contains($name, 'local') => 1,
                str_contains($name, 'dev') => 2,
                (bool) preg_match('/prod|deploy|acme|cloudflare|swarm|ci|test/', $name) => 9,
                default => 5,
            };
        };

        usort($files, fn ($a, $b) => [$rank($a), $a] <=> [$rank($b), $b]);

        return $files;
    }

    /**
     * Serviços do compose (todos os profiles, resolvido pelo próprio
     * docker compose — env_file e interpolação já aplicados).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function config(string $dir, ?string $file = null, bool $allProfiles = true): array
    {
        $command = ['docker', 'compose', ...($file ? ['-f', $file] : []), ...($allProfiles ? ['--profile', '*'] : []), 'config', '--format', 'json'];
        $result = Process::path($dir)->timeout(60)->run(SafeSubprocessEnv::wrap($command));

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'docker compose config falhou'.($file ? " para {$file}" : '').'.');
        }

        return json_decode($result->output(), true)['services'] ?? [];
    }

    /** Profile pra subir local: dev/local/development, senão o primeiro. */
    public static function pickProfile(array $profiles): string
    {
        return collect(['dev', 'local', 'development'])->first(fn ($p) => in_array($p, $profiles, true)) ?? $profiles[0];
    }

    /**
     * Resumo pro formulário: serviços, entrada sugerida, porta interna
     * e variáveis sugeridas (com {host}).
     *
     * @return array{services: array<int, array<string, mixed>>, web: ?string, port: ?int, env: array<string, array<string, string>>}
     */
    public static function describe(array $services): array
    {
        $web = self::guessWeb($services);
        $published = $web ? self::publishedPort($services[$web]) : null;

        return [
            'services' => collect($services)->map(fn ($s, $name) => [
                'name' => $name,
                'image' => $s['image'] ?? null,
                'build' => isset($s['build']),
                'profiles' => $s['profiles'] ?? [],
                'ports' => array_values(array_map(fn ($p) => [
                    'target' => (int) ($p['target'] ?? 0),
                    'published' => isset($p['published']) ? (int) $p['published'] : null,
                ], $s['ports'] ?? [])),
            ])->values()->all(),
            'web' => $web,
            'port' => $web ? self::internalPort($services[$web]) : null,
            'env' => self::suggestEnv($services, $published),
        ];
    }

    /**
     * Entrada = quem o browser acessa. Publica a 80 → nome típico de
     * front/proxy → primeiro que publica porta.
     */
    public static function guessWeb(array $services): ?string
    {
        $active = array_filter($services, fn ($s) => empty($s['profiles']));
        $pool = $active ?: $services;

        foreach ($pool as $name => $s) {
            foreach ($s['ports'] ?? [] as $p) {
                if ((int) ($p['target'] ?? 0) === 80) {
                    return $name;
                }
            }
        }

        foreach (['frontend', 'web', 'nginx', 'app', 'proxy', 'caddy'] as $name) {
            if (isset($pool[$name])) {
                return $name;
            }
        }

        foreach ($pool as $name => $s) {
            if (! empty($s['ports'])) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Porta em que o serviço escuta DENTRO do container (ports.target e
     * expose): 80 se estiver na lista, senão a primeira. $skip descarta
     * portas (ex.: as do Vite).
     */
    public static function internalPort(array $service, ?callable $skip = null): ?int
    {
        $targets = [
            ...array_map(fn ($p) => (int) (is_array($p) ? ($p['target'] ?? 0) : 0), $service['ports'] ?? []),
            ...array_map('intval', $service['expose'] ?? []),
        ];
        $targets = array_values(array_filter($targets, fn ($p) => $p > 0 && ! ($skip && $skip($p))));

        return in_array(80, $targets, true) ? 80 : ($targets[0] ?? null);
    }

    /**
     * Redes + labels do Traefik do serviço web (indentação de serviço).
     */
    public static function traefikYaml(array $webService, string $slug, int $port, string $network): string
    {
        $router = preg_replace('/[^a-z0-9-]/', '-', strtolower($slug));
        $networks = array_values(array_unique([...array_keys($webService['networks'] ?? ['default' => null]), $network]));

        return "    networks:\n".implode('', array_map(fn ($n) => "      - {$n}\n", $networks))
            ."    labels:\n"
            ."      - \"traefik.enable=true\"\n"
            ."      - \"traefik.http.routers.{$router}.rule=Host(`{$slug}.localhost`)\"\n"
            ."      - \"traefik.http.services.{$router}.loadbalancer.server.port={$port}\"\n"
            ."      - \"traefik.docker.network={$network}\"\n";
    }

    /** Rede da infra declarada como externa (fim do override). */
    public static function networksFooter(string $network): string
    {
        return "\nnetworks:\n  {$network}:\n    external: true\n";
    }

    private static function publishedPort(array $service): ?int
    {
        foreach ($service['ports'] ?? [] as $p) {
            if (! empty($p['published'])) {
                return (int) $p['published'];
            }
        }

        return null;
    }

    /**
     * Variáveis que apontam pro jeito "localhost:porta" do projeto e
     * precisam virar {slug}.localhost atrás do Traefik:
     * - valor com localhost/127.0.0.1 (porta da entrada some junto);
     * - variável *PORT* igual à porta que a entrada publicava → 80.
     * Só sugestão: o formulário mostra pra revisar.
     *
     * @return array<string, array<string, string>>
     */
    public static function suggestEnv(array $services, ?int $webPublished): array
    {
        $out = [];
        $active = array_filter($services, fn ($s) => empty($s['profiles']));

        // Hosts usados com a porta publicada da entrada (ex.: o .env do
        // repo aponta pra http://obiflow.obisoft.dev:3000) — esse host
        // também é "a entrada", mesmo sem ser localhost.
        $hosts = ['localhost', '127.0.0.1'];
        if ($webPublished) {
            foreach ($active as $s) {
                foreach ($s['environment'] ?? [] as $value) {
                    if (is_string($value) && preg_match_all("~://([a-zA-Z0-9.-]+):{$webPublished}(?!\\d)~", $value, $m)) {
                        $hosts = [...$hosts, ...$m[1]];
                    }
                }
            }
        }
        $hostPattern = implode('|', array_map(fn ($h) => preg_quote($h, '/'), array_unique($hosts)));

        foreach ($active as $name => $s) {
            foreach ($s['environment'] ?? [] as $key => $value) {
                if (! is_string($value) || $value === '') {
                    continue;
                }

                $new = preg_replace(
                    '/(?<![\w.-])(?:'.$hostPattern.')'.($webPublished ? "(?::{$webPublished})?" : '').'(?![\w.-]*\.\w|\d)/',
                    self::HOST,
                    $value
                );

                if ($webPublished && stripos($key, 'PORT') !== false && $value === (string) $webPublished) {
                    $new = '80';
                }

                if ($new !== $value) {
                    $out[$name][$key] = $new;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, string>>  $env  serviço → KEY → valor (pode ter {host})
     */
    /**
     * @param  array<int, string>  $connect  outros serviços que entram na rede da infra (API/worker que usam banco/redis do Cockpit)
     */
    public function setup(ProvisionRun $run, string $path, string $slug, string $file, string $web, int $port, array $env, bool $replace = false, array $connect = []): void
    {
        if (! is_file("{$path}/{$file}")) {
            throw new RuntimeException("{$file} não existe no repositório.");
        }

        // $replace: reconfigurando um projeto já registrado (MCP) — o
        // override local é nosso; só o versionado é intocável.
        if (is_file("{$path}/".self::OVERRIDE) && (! $replace || LocalFiles::tracked($path, self::OVERRIDE))) {
            throw new RuntimeException(self::OVERRIDE.' já vem no repositório — o Cockpit precisa desse nome pro override local.');
        }

        $services = self::config($path, $file);

        if (! isset($services[$web])) {
            throw new RuntimeException("Serviço {$web} não existe em {$file}.");
        }

        $host = "{$slug}.localhost";
        $env = array_map(fn ($vars) => array_map(fn ($v) => str_replace(self::HOST, $host, (string) $v), $vars), $env);

        foreach ($connect as $name) {
            if (! isset($services[$name])) {
                throw new RuntimeException("Serviço {$name} não existe em {$file}.");
            }
        }

        file_put_contents("{$path}/".self::OVERRIDE, self::override($services, $web, $port, $slug, $env, config('cockpit.infra.network'), $connect));

        // Sempre explícito: sem COMPOSE_FILE o compose escolhe sozinho
        // (compose.yaml antes de docker-compose.yml, compose.override.yml
        // antes do nosso) e o override do Cockpit podia ficar de fora.
        // Override que o repo já traz entra antes do nosso.
        $tracked = array_values(array_filter(
            ['compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yaml'],
            fn ($f) => is_file("{$path}/{$f}"),
        ));
        $vars = ['COMPOSE_FILE' => implode(':', [$file, ...$tracked, self::OVERRIDE])];

        $profiles = $services[$web]['profiles'] ?? [];
        if ($profiles !== []) {
            $vars['COMPOSE_PROFILES'] = self::pickProfile($profiles);
        }

        $this->writeRootEnv($run, $path, $vars);

        LocalFiles::exclude($path, LocalFiles::IGNORES);

        $published = collect($services)->filter(fn ($s) => ! empty($s['ports']))->keys()->implode(', ');
        $run->info("Override: {$web}:{$port} → http://{$host}".($published ? " · portas do host liberadas ({$published})" : '').($env ? ' · variáveis em '.implode(', ', array_keys($env)) : ''));
    }

    /**
     * @param  array<string, array<string, string>>  $env
     * @param  array<int, string>  $connect
     */
    public static function override(array $services, string $web, int $port, string $slug, array $env, string $network, array $connect = []): string
    {
        $names = array_values(array_unique([$web, ...array_keys(array_filter($services, fn ($s) => ! empty($s['ports']))), ...array_keys($env), ...$connect]));
        $y = "# Gerado pelo Cockpit — local (.git/info/exclude), nunca commitado.\nservices:\n";

        foreach ($names as $name) {
            if (! isset($services[$name])) {
                continue;
            }

            $y .= "  {$name}:\n";

            if (! empty($services[$name]['ports'])) {
                $y .= "    ports: !reset []\n";
            }

            if ($name === $web) {
                $y .= self::traefikYaml($services[$web], $slug, $port, $network);
            } elseif (in_array($name, $connect, true)) {
                $networks = array_values(array_unique([...array_keys($services[$name]['networks'] ?? ['default' => null]), $network]));
                $y .= "    networks:\n".implode('', array_map(fn ($n) => "      - {$n}\n", $networks));
            }

            if (! empty($env[$name])) {
                $y .= "    environment:\n";
                foreach ($env[$name] as $key => $value) {
                    // JSON string = escalar YAML entre aspas válido; $ → $$
                    // senão o compose tenta interpolar.
                    $y .= "      {$key}: ".json_encode(str_replace('$', '$$', $value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
                }
            }
        }

        return $y.self::networksFooter($network);
    }

    public function up(ProvisionRun $run, string $path): void
    {
        $run->step('Build e containers');
        $run->run(['docker', 'compose', 'up', '-d', '--build'], cwd: $path, timeout: 2400);
    }

    public function teardown(ProvisionRun $run, string $path): void
    {
        $run->run(['docker', 'compose', 'down', '-v', '--remove-orphans'], cwd: $path, timeout: 180, allowFailure: true);
    }

    /**
     * @param  array<string, string>  $vars
     */
    public function writeRootEnv(ProvisionRun $run, string $path, array $vars): void
    {
        LocalFiles::writeEnv($path, $vars);

        $tracked = Process::path($path)->run(SafeSubprocessEnv::wrap(['git', 'ls-files', '--error-unmatch', '.env']))->successful();
        if ($tracked) {
            $run->info('⚠ .env é versionado no repo — COMPOSE_FILE/COMPOSE_PROFILES vão aparecer no git status.');
        } else {
            LocalFiles::exclude($path, ['.env']);
        }

        $run->info('.env (raiz): '.implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($vars), $vars)));
    }
}
