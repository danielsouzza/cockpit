<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

/**
 * Sabe montar um projeto Laravel no padrão que os outros já usam:
 * compose base (roda sozinho com `--profile standalone`) +
 * docker-compose.override.yml gitignored que desliga banco/mail locais,
 * liga o app na rede `proxy` (infra compartilhada + Traefik em
 * {slug}.localhost) e fixa a porta do Vite. Serve tanto pra template
 * novo quanto pra repo clonado — no clonado, só escreve o que faltar.
 */
class LaravelStack
{
    /** Serviços "de infra" que o override desliga (profile standalone). */
    private const LOCAL_INFRA = '/^(database|db|mysql|mariadb|pgsql|postgres|postgresql|redis|mailhog|mailpit|pma|phpmyadmin|pgadmin|adminer|dbgate)$/';

    public static function detect(string $path): bool
    {
        return is_file("{$path}/artisan") && is_file("{$path}/composer.json");
    }

    /**
     * Conexões do config/database.php além da padrão que usam o mesmo
     * motor do serviço escolhido e leem o host de outra variável (ex.:
     * 'mysql_audit' com env('DB_HOST_AUDIT')). Chave = sufixo pro nome
     * do banco ("audit"); valor = variável de cada campo.
     *
     * Lido como texto: o config não roda fora do container do projeto.
     *
     * @return array<string, array<string, string>>
     */
    public static function extraConnections(string $path, string $engine): array
    {
        $config = @file_get_contents("{$path}/config/database.php");
        if (! $config) {
            return [];
        }

        $drivers = $engine === 'mysql' ? ['mysql', 'mariadb'] : ['pgsql'];
        preg_match_all("/'([\w-]+)'\s*=>\s*\[\s*'driver'\s*=>\s*'(\w+)'/", $config, $starts, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        $extras = [];
        foreach ($starts as $i => $match) {
            [$name, $driver] = [$match[1][0], $match[2][0]];
            $end = $starts[$i + 1][0][1] ?? strlen($config);
            $block = substr($config, $match[0][1], $end - $match[0][1]);

            $keys = [];
            foreach (['host', 'port', 'database', 'username', 'password'] as $field) {
                if (preg_match("/'{$field}'\s*=>\s*env\(\s*'([A-Z0-9_]+)'/", $block, $m)) {
                    $keys[$field] = $m[1];
                }
            }

            if (! in_array($driver, $drivers, true) || ! isset($keys['host'], $keys['database']) || $keys['host'] === 'DB_HOST') {
                continue;
            }

            $suffix = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(preg_replace('/^(mysql|mariadb|pgsql)[_-]?/', '', $name))), '_') ?: $name;
            $extras[$suffix] = $keys;
        }

        return $extras;
    }

    public static function hasFrontend(string $path): bool
    {
        $package = json_decode((string) @file_get_contents("{$path}/package.json"), true);

        return is_array($package) && isset($package['scripts']['dev'])
            && (glob("{$path}/vite.config.*") ?: []) !== [];
    }

    /**
     * Esqueleto do template, sem instalar nada: --no-install/--no-scripts
     * porque o composer descartável não tem as extensões do app — o
     * `composer install` de verdade roda depois, dentro do container do
     * próprio projeto. -u 1000: arquivos ficam do usuário do host.
     */
    public function scaffold(ProvisionRun $run, string $package, string $path): void
    {
        $parent = dirname($path);

        $run->run([
            'docker', 'run', '--rm', '-u', '1000:1000',
            '-e', 'COMPOSER_HOME=/tmp/composer',
            '-v', "{$parent}:/work", '-w', '/work',
            'composer:2', 'create-project', $package, basename($path),
            '--no-install', '--no-scripts', '--no-interaction', '--prefer-dist',
        ], timeout: 600);

        if (! self::detect($path)) {
            throw new RuntimeException("create-project terminou mas {$path} não parece um projeto Laravel.");
        }
    }

    /**
     * Copia Dockerfile/compose base do stub se o projeto não tiver
     * compose próprio. Retorna se usou o stub (Dockerfile conhecido —
     * www-data já alinhado ao uid do host).
     */
    public function ensureDockerFiles(ProvisionRun $run, string $path, string $slug, bool $frontend): bool
    {
        if ($this->composeFile($path) !== null) {
            $run->info('docker-compose do projeto mantido.');

            return false;
        }

        $stub = TemplateCatalog::stackPath('laravel');

        $node = $frontend ? <<<'YAML'
              node:
                image: "node:22"
                working_dir: /var/www
                volumes:
                  - ./:/var/www
                ports:
                  - "${VITE_PORT:-5173}:${VITE_PORT:-5173}"
                command: ["npm", "run", "dev", "--", "--host", "0.0.0.0", "--port", "${VITE_PORT:-5173}"]

            YAML : '';

        $compose = str_replace(
            ['{{SLUG}}', "{{NODE_SERVICE}}\n"],
            [$slug, $node !== '' ? $node."\n" : ''],
            (string) file_get_contents("{$stub}/docker-compose.yaml"),
        );
        file_put_contents("{$path}/docker-compose.yaml", $compose);

        if (! is_file("{$path}/Dockerfile")) {
            copy("{$stub}/Dockerfile", "{$path}/Dockerfile");
            @mkdir("{$path}/docker", 0755, true);
            foreach (['vhost.conf', 'supervisord.conf'] as $file) {
                if (! is_file("{$path}/docker/{$file}")) {
                    copy("{$stub}/docker/{$file}", "{$path}/docker/{$file}");
                }
            }
        }

        $run->info('Dockerfile + docker-compose.yaml gerados (padrão Cockpit).');

        return true;
    }

    /**
     * .env a partir do existente ou do .env.example — só as chaves de
     * URL e dos serviços escolhidos mudam, o resto fica como veio.
     *
     * @param  array<string, string>  $services  variáveis dos serviços (ServiceManager::connectionEnv)
     */
    public function writeEnv(ProvisionRun $run, string $path, string $name, string $slug, array $services, bool $sqlite, ?int $vitePort): void
    {
        $env = is_file("{$path}/.env")
            ? file_get_contents("{$path}/.env")
            : (is_file("{$path}/.env.example") ? file_get_contents("{$path}/.env.example") : '');

        $env = str_replace("\r\n", "\n", (string) $env);

        $values = [
            'APP_NAME' => '"'.addcslashes($name, '"').'"',
            'APP_ENV' => 'local',
            'APP_DEBUG' => 'true',
            'APP_URL' => "http://{$slug}.localhost",
            'SESSION_DOMAIN' => 'null',
            'WWWUSER' => '1000',
            'WWWGROUP' => '1000',
        ];

        $values += $services;

        // Redis do Cockpit não tem senha; a herdada do .env.example faria o AUTH falhar.
        if (isset($services['REDIS_HOST'])) {
            $values['REDIS_PASSWORD'] = 'null';
        }

        if ($sqlite) {
            $values['DB_CONNECTION'] = 'sqlite';
            @mkdir("{$path}/database", 0755, true);
            if (! is_file("{$path}/database/database.sqlite")) {
                touch("{$path}/database/database.sqlite");
            }
        }

        if ($vitePort !== null) {
            $values['VITE_PORT'] = (string) $vitePort;
        }

        foreach ($values as $key => $value) {
            $env = LocalFiles::setEnv($env, $key, $value);
        }

        file_put_contents("{$path}/.env", rtrim($env, "\n")."\n");
        $run->info('.env escrito (APP_URL'.($services ? ', '.implode(', ', array_keys($services)) : '').').');
    }

    /**
     * Repo com tudo atrás de `profiles:` (ex.: `app` em ["dev"], subido
     * com `docker compose --profile dev up`): sem profile o compose não
     * enxerga serviço nenhum. Grava COMPOSE_PROFILES no .env do projeto
     * — o compose lê de lá sozinho, então todo `docker compose` depois
     * (boot, override, Cockpit, code-server) já sai com o profile certo.
     */
    public function ensureComposeProfile(ProvisionRun $run, string $path): void
    {
        $env = (string) @file_get_contents("{$path}/.env");

        if (preg_match('/^COMPOSE_PROFILES=.+$/m', $env)) {
            return;
        }

        $active = $this->services($run, $path);
        if ($active !== [] && $this->findWebService($active) !== null) {
            return;
        }

        $all = ComposeStack::config($path);
        $web = $this->findWebService($all);
        $profiles = $web !== null ? ($all[$web]['profiles'] ?? []) : [];

        if ($profiles === []) {
            return;
        }

        $profile = ComposeStack::pickProfile($profiles);

        LocalFiles::writeEnv($path, ['COMPOSE_PROFILES' => $profile]);
        $run->info("Serviço {$web} só existe no profile \"{$profile}\" — COMPOSE_PROFILES={$profile} no .env.");
    }

    /**
     * docker-compose.override.yml no padrão dos outros projetos. Lê o
     * compose base resolvido (`docker compose config`) pra saber nomes
     * reais: serviço web (`app`, `laravel.test` do Sail…), serviço do
     * Vite, redes do web e quais serviços locais de infra desligar.
     */
    /**
     * @param  array<string, string>  $env  serviços escolhidos — repetidos no
     *                                      environment do web porque compose de
     *                                      projeto às vezes fixa REDIS_HOST etc.
     */
    public function writeOverride(ProvisionRun $run, string $path, string $slug, ?int $vitePort, array $env = []): void
    {
        if (is_file("{$path}/docker-compose.override.yml")) {
            $run->info('docker-compose.override.yml já existe — mantido como está.');

            return;
        }

        $services = $this->services($run, $path);

        if ($services === []) {
            throw new RuntimeException('docker compose config não listou nenhum serviço.');
        }

        $web = $this->webService($services);
        $node = isset($services['node']) ? 'node' : (isset($services['vite']) ? 'vite' : null);
        $disabled = array_values(array_filter(array_keys($services), fn ($s) => $s !== $web && preg_match(self::LOCAL_INFRA, $s)));
        // Porta do web pro Traefik: a do container, sem as do Vite; 80 se o compose não disser.
        $webPort = ComposeStack::internalPort($services[$web], fn ($p) => $p === $vitePort || ($p >= 5173 && $p <= 5299)) ?? 80;

        $infra = config('cockpit.infra');
        $y = "services:\n";
        $y .= "  {$web}:\n";

        if ($node === null && $vitePort !== null) {
            // Sail: Vite roda dentro do próprio container web.
            $y .= "    ports: !override\n      - \"{$vitePort}:{$vitePort}\"\n";
        } else {
            $y .= "    ports: !reset []\n";
        }

        $dependsOn = array_intersect(array_keys($services[$web]['depends_on'] ?? []), $disabled);
        if ($dependsOn !== []) {
            $y .= "    depends_on:\n";
            foreach ($dependsOn as $dep) {
                $y .= "      {$dep}:\n        condition: service_started\n        required: false\n";
            }
        }

        $hostEnv = array_intersect_key($env, array_flip(['MAIL_HOST', 'MAIL_PORT', 'REDIS_HOST', 'REDIS_PORT', 'DB_HOST', 'DB_PORT']));
        if ($node === null && $vitePort !== null) {
            $hostEnv['VITE_PORT'] = (string) $vitePort;
        }
        if ($hostEnv !== []) {
            $y .= "    environment:\n".implode('', array_map(fn ($k, $v) => "      {$k}: \"{$v}\"\n", array_keys($hostEnv), $hostEnv));
        }
        if ($node === null && $vitePort !== null) {

            $mounts = $this->viteWrapper($run, $path, $services[$web]);
            if ($mounts !== []) {
                $y .= "    volumes:\n".implode('', array_map(fn ($m) => "      - {$m}\n", $mounts));
            }
        }
        $y .= ComposeStack::traefikYaml($services[$web], $slug, $webPort, $infra['network']);

        if ($node !== null && $vitePort !== null) {
            // Mesmo número dos dois lados + --port na CLI — ver
            // WorktreeInstanceService::writeOverride (public/hot e HMR
            // usam a porta em que o Vite ESCUTA).
            $y .= "\n  {$node}:\n";
            $y .= "    ports: !override\n      - \"{$vitePort}:{$vitePort}\"\n";
            $y .= "    environment:\n      VITE_PORT: \"{$vitePort}\"\n      VITE_HOST_PORT: \"{$vitePort}\"\n";
            $y .= "    command: [\"npm\", \"run\", \"dev\", \"--\", \"--host\", \"0.0.0.0\", \"--port\", \"{$vitePort}\", \"--strictPort\"]\n";
        }

        foreach ($disabled as $service) {
            $y .= "\n  {$service}:\n    profiles: !override [\"standalone\"]\n";
        }

        $y .= ComposeStack::networksFooter($infra['network']);

        file_put_contents("{$path}/docker-compose.override.yml", $y);
        $run->info("Override gerado: {$web} → {$slug}.localhost".($vitePort ? ", Vite :{$vitePort}" : '').($disabled ? ', desligados: '.implode(', ', $disabled) : ''));
    }

    /**
     * Vite do template escutando fora do container e mandando o browser
     * pra localhost:{porta} (hot file + HMR). Só mexe se o config não
     * tiver `server:` — repo clonado com config próprio fica intocado.
     */
    public function patchViteConfig(ProvisionRun $run, string $path): void
    {
        $file = collect(glob("{$path}/vite.config.*") ?: [])->first();

        if (! $file) {
            return;
        }

        $content = (string) file_get_contents($file);

        if (preg_match('/^\s*server\s*:/m', $content)) {
            $run->info(basename($file).' já tem server: — mantido.');

            return;
        }

        $server = "    server: {\n".
            "        host: '0.0.0.0',\n".
            "        port: Number(process.env.VITE_PORT ?? 5173),\n".
            "        strictPort: true,\n".
            "        hmr: { host: 'localhost' },\n".
            "    },\n";

        $patched = preg_replace('/defineConfig\(\s*\{\s*\n/', "\$0{$server}", $content, 1, $count);

        if ($count === 0) {
            $run->info('Não achei defineConfig({ em '.basename($file).' — configure server.host/hmr à mão.');

            return;
        }

        file_put_contents($file, $patched);
        $run->info(basename($file).': server/HMR configurados pro container.');
    }

    /**
     * Vite rodando DENTRO do container web (supervisord/Sail chamando
     * `npm run dev`) com porta fixa no vite.config: não dá pra passar
     * --port nem --config. Então, igual ao compose override: um
     * vite.config.cockpit.* local, montado por cima do vite.config.* só
     * dentro do container, que importa o config do projeto (montado ao
     * lado como vite.config.project.*, mesma pasta → caminhos relativos
     * e __dirname iguais) e troca só a porta por VITE_PORT. No host e no
     * git o config do repo fica intocado.
     *
     * @return array<int, string> volumes pro override ([] = não precisa)
     */
    private function viteWrapper(ProvisionRun $run, string $path, array $web): array
    {
        $config = collect(['js', 'mjs', 'ts', 'mts'])
            ->map(fn ($ext) => "vite.config.{$ext}")
            ->first(fn ($f) => is_file("{$path}/{$f}"));

        // Sem config, ou config que já lê VITE_PORT (template do Cockpit).
        if ($config === null || str_contains((string) file_get_contents("{$path}/{$config}"), 'VITE_PORT')) {
            return [];
        }

        $target = collect($web['volumes'] ?? [])
            ->first(fn ($v) => ($v['type'] ?? null) === 'bind' && rtrim($v['source'] ?? '', '/') === rtrim($path, '/'))['target'] ?? null;

        if ($target === null) {
            $run->info("⚠ {$config}: não achei a pasta do projeto montada no container — Vite fica na porta do config.");

            return [];
        }

        $ext = pathinfo($config, PATHINFO_EXTENSION);
        $wrapper = "vite.config.cockpit.{$ext}";
        $project = "vite.config.project.{$ext}";

        file_put_contents("{$path}/{$wrapper}", <<<JS
            // Gerado pelo Cockpit — só local (.git/info/exclude), nunca commitado.
            // Montado por cima de {$config} DENTRO do container (ver
            // docker-compose.override.yml): mesmo config do projeto, só que o
            // Vite escuta na porta que o Cockpit reservou (VITE_PORT).
            import { mergeConfig } from 'vite';
            import project from './{$project}';

            const port = Number(process.env.VITE_PORT);

            export default async (env) => {
                const base = typeof project === 'function' ? await project(env) : await project;

                return port ? mergeConfig(base, { server: { port, strictPort: true, hmr: { port } } }) : base;
            };

            JS);

        // Ponto de montagem: sem ele o Docker cria um arquivo vazio de root.
        file_put_contents("{$path}/{$project}", "// Ponto de montagem do Cockpit (o {$config} real aparece aqui dentro do container).\n");

        LocalFiles::exclude($path, [$wrapper, $project]);
        $run->info("{$config}: Vite na porta do Cockpit via {$wrapper} (montado só no container).");

        $target = rtrim($target, '/');

        return [
            "./{$wrapper}:{$target}/{$config}:ro",
            "./{$config}:{$target}/{$project}:ro",
        ];
    }

    public function ensureGitignore(string $path): void
    {
        LocalFiles::exclude($path, LocalFiles::IGNORES);
    }

    /**
     * Sobe e instala. $ownDockerfile = Dockerfile do stub (www-data já é
     * uid 1000) → composer roda como www-data e nada fica de root. Com
     * Dockerfile do próprio projeto não dá pra saber o usuário — roda
     * como o container quiser e devolve a posse ao host no fim, mais o
     * chmod de storage que o WorktreeInstanceService já precisou.
     */
    public function boot(ProvisionRun $run, string $path, bool $ownDockerfile, bool $migrate): void
    {
        $services = $this->services($run, $path);
        $web = $this->webService($services);
        $node = isset($services['node']) ? 'node' : (isset($services['vite']) ? 'vite' : null);

        $run->step('Build e containers');
        $run->run(['docker', 'compose', 'up', '-d', '--build', $web], cwd: $path, timeout: 1200);

        $as = $ownDockerfile ? ['-u', 'www-data'] : [];

        if (! $ownDockerfile) {
            $this->waitForContainerSetup($run, $path, $web);
        }

        $run->step('composer install');
        $run->run(['docker', 'compose', 'exec', '-T', ...$as, '-e', 'COMPOSER_HOME=/tmp/composer', $web, 'composer', 'install', '--no-interaction', '--no-progress'], cwd: $path, timeout: 1200);

        if (! preg_match('/^APP_KEY=.+$/m', (string) file_get_contents("{$path}/.env"))) {
            $run->run(['docker', 'compose', 'exec', '-T', ...$as, $web, 'php', 'artisan', 'key:generate', '--force'], cwd: $path);
        }

        if ($node !== null) {
            $run->step('npm install');
            $run->run(['docker', 'compose', 'run', '--rm', '--no-deps', '-u', '1000:1000', '-e', 'npm_config_cache=/tmp/.npm', $node, 'npm', 'install', '--no-fund', '--no-audit'], cwd: $path, timeout: 1200);
        }

        if (! $ownDockerfile) {
            $run->run(['docker', 'run', '--rm', '-v', "{$path}:/target", 'alpine', 'chown', '-R', '1000:1000', '/target'], timeout: 300, allowFailure: true, quiet: true);
            $run->run(['docker', 'compose', 'exec', '-T', $web, 'chmod', '-R', '777', 'storage', 'bootstrap/cache'], cwd: $path, allowFailure: true);
        }

        // Migration que falha não desfaz o projeto: clone, build e
        // dependências já valeram; dá pra corrigir e rodar de novo.
        if ($migrate) {
            $run->step('Migrations');
            try {
                $run->run(['docker', 'compose', 'exec', '-T', ...$as, $web, 'php', 'artisan', 'migrate', '--force'], cwd: $path, timeout: 300);
            } catch (Throwable $e) {
                $run->info("\n⚠ Migrations falharam — projeto mantido. Corrija o .env e rode `php artisan migrate` no terminal do projeto.");
            }
        }

        $run->step('Subindo tudo');
        $run->run(['docker', 'compose', 'up', '-d'], cwd: $path, timeout: 300);
    }

    /**
     * Muito Dockerfile de projeto tem entrypoint que roda `composer
     * install`/`npm install` sozinho quando vendor/node_modules estão
     * vazios. Rodar o nosso composer junto = dois no mesmo vendor/, um
     * apagando o tmp-*.zip do outro ("unzip: can't open ..."). Espera o
     * PID 1 sair do script de entrypoint e nenhum install estar rodando
     * (duas leituras seguidas, pra não pegar o intervalo entre o chown e
     * o composer do entrypoint). Só /proc + sh: imagem php oficial nem
     * tem pgrep/ps.
     */
    private function waitForContainerSetup(ProvisionRun $run, string $path, string $web): void
    {
        // "install": algum composer/npm install rodando (fora o PID 1 —
        // `command: sh -c "composer install && serve"` ficaria ocupado
        // pra sempre). "entrypoint": PID 1 ainda é o script de entrada —
        // só vale nos primeiros minutos, há entrypoint que nunca dá exec.
        $probe = <<<'SH'
            self="$(tr '\0' ' ' < /proc/$$/cmdline)"
            for p in /proc/[0-9]*; do
                [ "$p" = /proc/1 ] && continue
                cmd="$(tr '\0' ' ' < "$p/cmdline" 2>/dev/null)"
                # A própria probe e os subshells dela têm este texto no cmdline.
                [ "$cmd" = "$self" ] && continue
                case "$cmd" in
                    *"composer install"*|*"npm install"*|*"npm ci"*|*"yarn install"*|*"pnpm install"*|*"bun install"*) echo install; exit ;;
                esac
            done
            case "$(tr '\0' ' ' < /proc/1/cmdline 2>/dev/null)" in *entrypoint*) echo entrypoint; exit ;; esac
            echo idle
            SH;

        $run->step('Esperando o setup do próprio container');
        $idle = 0;
        $failures = 0;
        $start = time();

        while (time() - $start < 900) {
            // Process direto: run() logaria o comando a cada 5s.
            $result = Process::path($path)->timeout(30)
                ->run(SafeSubprocessEnv::wrap(['docker', 'compose', 'exec', '-T', $web, 'sh', '-c', $probe]));

            if (! $result->successful()) {
                // Container caiu/reiniciando ou sem `sh`: esperar não resolve.
                if (++$failures >= 3) {
                    throw new RuntimeException("Container '{$web}' não responde: ".trim($result->errorOutput() ?: $result->output()));
                }
            } else {
                $failures = 0;
                $state = trim($result->output());
                $busy = $state === 'install' || ($state === 'entrypoint' && time() - $start < 180);
                $idle = $busy ? 0 : $idle + 1;
            }

            if ($idle >= 2) {
                $run->info('Container pronto.');

                return;
            }

            sleep(5);
        }

        $run->info('⚠ Entrypoint ainda ocupado depois de 15 min — seguindo assim mesmo.');
    }

    /**
     * Confere de verdade, pelo Traefik, que {slug}.localhost responde.
     * Não-fatal: projeto pode precisar de ajuste manual e ainda assim
     * deve ficar registrado.
     */
    public function healthCheck(ProvisionRun $run, string $slug, int $attempts = 10): void
    {
        for ($i = 0; $i < $attempts; $i++) {
            try {
                $status = Http::withHeaders(['Host' => "{$slug}.localhost"])->timeout(10)->get('http://traefik')->status();

                if ($status < 500 && $status !== 404) {
                    $run->info("http://{$slug}.localhost → HTTP {$status} ✓");

                    return;
                }
            } catch (Throwable) {
                $status = 'sem resposta';
            }

            sleep(3);
        }

        $run->info("⚠ http://{$slug}.localhost ainda responde {$status} — veja os logs do container.");
    }

    private function composeFile(string $path): ?string
    {
        foreach (ComposeStack::DEFAULT_FILES as $file) {
            if (is_file("{$path}/{$file}")) {
                return $file;
            }
        }

        return null;
    }

    /** Serviços ativos (profiles do .env), já com o override aplicado. */
    private function services(ProvisionRun $run, string $path): array
    {
        return ComposeStack::config($path, allProfiles: false);
    }

    private function webService(array $services): string
    {
        return $this->findWebService($services)
            ?? throw new RuntimeException('Não achei o serviço web no compose (app / laravel.test / com build).');
    }

    private function findWebService(array $services): ?string
    {
        foreach (['app', 'laravel.test', 'web', 'php'] as $name) {
            if (isset($services[$name])) {
                return $name;
            }
        }

        foreach ($services as $name => $service) {
            if (isset($service['build'])) {
                return $name;
            }
        }

        return null;
    }
}
