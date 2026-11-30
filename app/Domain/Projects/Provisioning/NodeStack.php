<?php

namespace App\Domain\Projects\Provisioning;

use RuntimeException;

/**
 * Projeto front/Node sem compose de dev (Vue/React/Vite, Next, Node
 * simples, HTML puro) — o "botão implantar" do EasyPanel: detecta o que
 * dá (gerenciador, framework, versão do Node, porta) e o formulário deixa
 * corrigir os comandos. Vira um compose LOCAL com a imagem oficial do
 * Node rodando o dev server do próprio projeto, pasta montada (hot
 * reload) — daí preview, logs, iniciar/parar e worktrees funcionam igual
 * aos outros projetos, porque tudo continua sendo `docker compose`.
 *
 * - docker-compose.override.yml: o único arquivo do stack (o repo não
 *   tem compose, ou o que tem é de produção), serviço `web` no Traefik;
 * - .env da raiz: COMPOSE_FILE apontando pra ele;
 * - os dois no .git/info/exclude.
 *
 * HTML sem package.json → nginx servindo a pasta.
 */
class NodeStack
{
    public const SERVICE = 'web';

    public const DEFAULT_NODE = 22;

    private const OVERRIDE = 'docker-compose.override.yml';

    private const LOCKS = ['pnpm-lock.yaml' => 'pnpm', 'yarn.lock' => 'yarn', 'package-lock.json' => 'npm', 'npm-shrinkwrap.json' => 'npm'];

    /**
     * Framework → binário no script, porta padrão, args do dev server
     * (escutar em 0.0.0.0 é obrigatório dentro do container) e variáveis.
     * Ordem importa: next/nuxt/astro antes do vite que vem junto.
     */
    private const FRAMEWORKS = [
        'next' => ['label' => 'Next.js', 'bin' => 'next', 'skip' => 'build|start|export|lint', 'port' => 3000, 'args' => '-H 0.0.0.0 -p {port}'],
        'nuxt' => ['label' => 'Nuxt', 'bin' => 'nuxt|nuxi', 'skip' => 'build|generate|preview|start', 'port' => 3000, 'args' => '--host 0.0.0.0 --port {port}'],
        'astro' => ['label' => 'Astro', 'bin' => 'astro', 'port' => 4321, 'args' => '--host 0.0.0.0 --port {port}'],
        'vite' => ['label' => 'Vite', 'bin' => 'vite', 'port' => 5173, 'args' => '--host 0.0.0.0 --port {port} --strictPort'],
        '@vue/cli-service' => ['label' => 'Vue CLI', 'bin' => 'vue-cli-service', 'port' => 8080, 'args' => '--host 0.0.0.0 --port {port}'],
        'react-scripts' => ['label' => 'Create React App', 'bin' => 'react-scripts', 'port' => 3000, 'args' => '',
            // WDS_SOCKET_PORT=0: HMR usa a porta da página (80, Traefik).
            'env' => ['HOST' => '0.0.0.0', 'PORT' => '{port}', 'BROWSER' => 'none', 'WDS_SOCKET_PORT' => '0', 'DANGEROUSLY_DISABLE_HOST_CHECK' => 'true']],
    ];

    /**
     * O que rodar, ou null se não for projeto Node/HTML.
     *
     * @return array{kind: string, label: string, node: ?int, install: string, command: string, port: int, env: array<string, string>}|null
     */
    public static function detect(string $dir): ?array
    {
        $package = is_file("{$dir}/package.json") ? json_decode((string) file_get_contents("{$dir}/package.json"), true) : null;
        $scripts = is_array($package) ? (array) ($package['scripts'] ?? []) : [];

        if (! is_array($package) || ! array_intersect_key($scripts, array_flip(['dev', 'serve', 'start', 'develop']))) {
            return is_file("{$dir}/index.html")
                ? ['kind' => 'static', 'label' => 'HTML estático (nginx)', 'node' => null, 'install' => '', 'command' => '', 'port' => 80, 'env' => []]
                : null;
        }

        $deps = [...(array) ($package['dependencies'] ?? []), ...(array) ($package['devDependencies'] ?? [])];
        $pm = self::manager($dir, $package);

        foreach (self::FRAMEWORKS as $dep => $fw) {
            if (! isset($deps[$dep])) {
                continue;
            }

            $script = self::script($scripts, $fw['bin'], $fw['skip'] ?? 'build|preview|generate|export');
            if (! $script) {
                continue;
            }

            $port = $fw['port'];
            $args = str_replace('{port}', (string) $port, $fw['args']);

            return [
                'kind' => 'node',
                'label' => $fw['label'],
                'node' => self::nodeVersion($dir, $package),
                'install' => self::install($dir, $pm),
                'command' => self::runScript($pm, $script, $args),
                'port' => $port,
                'env' => array_map(fn ($v) => str_replace('{port}', (string) $port, $v), $fw['env'] ?? []),
            ];
        }

        // Node genérico (Express, server.js…): PORT/HOST por variável.
        $script = collect(['dev', 'start', 'serve', 'develop'])->first(fn ($s) => isset($scripts[$s]));

        return [
            'kind' => 'node',
            'label' => 'Node',
            'node' => self::nodeVersion($dir, $package),
            'install' => self::install($dir, $pm),
            'command' => self::runScript($pm, $script, ''),
            'port' => 3000,
            'env' => ['HOST' => '0.0.0.0', 'PORT' => '3000'],
        ];
    }

    /**
     * Compose do projeto (vai inteiro pro override local).
     *
     * @param  array{kind: string, node?: ?int, install?: string, command?: string, port: int}  $preset
     * @param  array<string, string>  $env
     */
    public static function compose(array $preset, string $slug, array $env, string $user, string $network, ?string $lock): string
    {
        $port = (int) $preset['port'];
        $y = "# Gerado pelo Cockpit — local (.git/info/exclude), nunca commitado.\nservices:\n  ".self::SERVICE.":\n";

        if ($preset['kind'] === 'static') {
            $y .= "    image: nginx:alpine\n"
                ."    volumes:\n      - .:/usr/share/nginx/html:ro\n";
        } else {
            $command = trim((string) ($preset['command'] ?? ''));
            if ($command === '') {
                throw new RuntimeException('Comando pra rodar o projeto está vazio.');
            }

            // Instala só sem node_modules ou com lock mais novo que ele
            // (pull/troca de branch) — `npm ci` toda vez apagaria tudo.
            $install = trim((string) ($preset['install'] ?? ''));
            $script = $install === '' ? "exec {$command}" : sprintf(
                'set -e; if [ ! -d node_modules ]%s; then %s; touch node_modules; fi; exec %s',
                $lock ? " || [ {$lock} -nt node_modules ]" : '',
                $install,
                $command,
            );

            $env = [
                // uid do host não existe no /etc/passwd da imagem: sem
                // HOME gravável o npm/corepack não tem onde pôr cache.
                'HOME' => '/tmp',
                'COREPACK_ENABLE_DOWNLOAD_PROMPT' => '0',
                ...$env,
            ];

            $y .= '    image: node:'.((int) ($preset['node'] ?? 0) ?: self::DEFAULT_NODE)."-bookworm\n"
                ."    user: \"{$user}\"\n"
                ."    working_dir: /app\n"
                ."    volumes:\n      - .:/app\n"
                .'    command: '.self::yamlString(['sh', '-c', $script])."\n";
        }

        if ($env) {
            $y .= "    environment:\n";
            foreach ($env as $key => $value) {
                $y .= "      {$key}: ".self::yamlString((string) $value)."\n";
            }
        }

        return $y.ComposeStack::traefikYaml(['networks' => ['default' => null]], $slug, $port, $network).ComposeStack::networksFooter($network);
    }

    /**
     * Template stack `node`: `npx <create-*> <pasta> <flags>` e `npm
     * install` num container descartável — o lockfile já entra no
     * commit inicial e a 1ª subida usa `npm ci`.
     *
     * @param  array<int, string>  $create  ex.: ['create-vue@latest', '--typescript']
     */
    public function scaffold(ProvisionRun $run, array $create, string $path): void
    {
        if ($create === []) {
            throw new RuntimeException('Template sem "create" no template.json.');
        }

        $parent = dirname($path);
        $name = basename($path);
        $user = (fileowner($parent) ?: 1000).':'.(filegroup($parent) ?: 1000);

        $run->run([
            'docker', 'run', '--rm', '-u', $user,
            '-e', 'HOME=/tmp', '-e', 'npm_config_cache=/tmp/.npm', '-e', 'npm_config_update_notifier=false',
            '-v', "{$parent}:/work", '-w', '/work',
            'node:'.self::DEFAULT_NODE.'-bookworm',
            // "$@" = <create-*> <pasta> <flags>; $2 = pasta.
            'sh', '-c', 'npx --yes "$@" && cd "$2" && npm install --no-audit --no-fund', 'sh', $create[0], $name, ...array_slice($create, 1),
        ], timeout: 900);

        if (! is_file("{$path}/package.json")) {
            throw new RuntimeException("{$create[0]} terminou mas {$path} não tem package.json.");
        }
    }

    /**
     * @param  array{kind: string, node?: ?int, install?: string, command?: string, port: int}  $preset
     * @param  array<string, string>  $env  pode ter {host}
     */
    public function setup(ProvisionRun $run, ComposeStack $compose, string $path, string $slug, array $preset, array $env, bool $replace = false): void
    {
        if (is_file("{$path}/".self::OVERRIDE) && (! $replace || LocalFiles::tracked($path, self::OVERRIDE))) {
            throw new RuntimeException(self::OVERRIDE.' já vem no repositório — o Cockpit precisa desse nome pro override local.');
        }

        $host = "{$slug}.localhost";
        $env = array_map(fn ($v) => str_replace(ComposeStack::HOST, $host, (string) $v), $env);

        // Mesmo dono da pasta de projetos: node_modules/cache do Vite
        // saem do usuário do host, não de root.
        $root = dirname($path);
        $user = (fileowner($root) ?: 1000).':'.(filegroup($root) ?: 1000);
        $lock = collect(array_keys(self::LOCKS))->first(fn ($f) => is_file("{$path}/{$f}"));

        file_put_contents("{$path}/".self::OVERRIDE, self::compose($preset, $slug, $env, $user, config('cockpit.infra.network'), $lock));

        $compose->writeRootEnv($run, $path, ['COMPOSE_FILE' => self::OVERRIDE]);
        LocalFiles::exclude($path, LocalFiles::IGNORES);

        $run->info($preset['kind'] === 'static'
            ? "nginx servindo a pasta → http://{$host}"
            : 'node:'.((int) ($preset['node'] ?? 0) ?: self::DEFAULT_NODE)." · {$preset['command']} → http://{$host} (porta {$preset['port']})");
    }

    private static function manager(string $dir, array $package): string
    {
        if (preg_match('/^(pnpm|yarn|npm)@/', (string) ($package['packageManager'] ?? ''), $m)) {
            return $m[1];
        }

        foreach (self::LOCKS as $file => $pm) {
            if (is_file("{$dir}/{$file}")) {
                return $pm;
            }
        }

        return 'npm';
    }

    private static function install(string $dir, string $pm): string
    {
        return match ($pm) {
            'pnpm' => 'corepack pnpm install --frozen-lockfile',
            'yarn' => 'corepack yarn install',
            default => is_file("{$dir}/package-lock.json") || is_file("{$dir}/npm-shrinkwrap.json") ? 'npm ci' : 'npm install',
        };
    }

    private static function runScript(string $pm, string $script, string $args): string
    {
        $base = $pm === 'npm' ? "npm run {$script}" : "corepack {$pm} run {$script}";

        // npm precisa do `--` pra repassar args ao script; pnpm/yarn não.
        return $args === '' ? $base : ($pm === 'npm' ? "{$base} -- {$args}" : "{$base} {$args}");
    }

    /** Script que chama o dev server do framework (dev antes de start). */
    private static function script(array $scripts, string $bin, string $skip): ?string
    {
        foreach (['dev', 'serve', 'develop', 'start'] as $name) {
            $body = (string) ($scripts[$name] ?? '');

            if (preg_match("~(^|[\\s&;|/])({$bin})(\\s|$)~", $body) && ! preg_match("~\\b({$bin})\\s+({$skip})\\b~", $body)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * .nvmrc / .node-version → engines.node → FROM node:X do Dockerfile.
     * Só o major; ">=18" sobe pro padrão se o padrão atende.
     */
    public static function nodeVersion(string $dir, array $package = []): int
    {
        foreach (['.nvmrc', '.node-version'] as $file) {
            if (is_file("{$dir}/{$file}") && preg_match('/^\s*v?(\d+)/', (string) file_get_contents("{$dir}/{$file}"), $m)) {
                return self::clamp((int) $m[1]);
            }
        }

        $engines = (string) ($package['engines']['node'] ?? '');
        if (preg_match('/(>=?)?\s*v?(\d+)/', $engines, $m)) {
            $major = (int) $m[2];

            return self::clamp($m[1] !== '' && $major <= self::DEFAULT_NODE ? self::DEFAULT_NODE : $major);
        }

        if (is_file("{$dir}/Dockerfile") && preg_match('/^FROM\s+(?:--\S+\s+)*node:(\d+)/mi', (string) file_get_contents("{$dir}/Dockerfile"), $m)) {
            return self::clamp((int) $m[1]);
        }

        return self::DEFAULT_NODE;
    }

    private static function clamp(int $major): int
    {
        return $major >= 14 && $major <= 30 ? $major : self::DEFAULT_NODE;
    }

    /** JSON = escalar YAML válido; $ → $$ senão o compose interpola. */
    private static function yamlString(string|array $value): string
    {
        $escape = fn ($v) => str_replace('$', '$$', $v);

        return json_encode(is_array($value) ? array_map($escape, $value) : $escape($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
