<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Integrations\Services\GitHubClient;
use App\Domain\Projects\Android\AndroidDevice;
use App\Domain\Projects\Services\PortAllocator;
use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Domain\Projects\Setup\SetupSession;
use App\Domain\Services\ServiceDatabases;
use App\Domain\Services\ServiceManager;
use App\Models\Integration;
use App\Models\Project;
use App\Models\ProjectProvision;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Novo projeto" do começo ao fim — template ou clone do GitHub caem no
 * mesmo pipeline: pasta → Docker (compose/override no padrão) → banco
 * num serviço do Cockpit → .env → containers + dependências →
 * registro no Cockpit (hooks). Roda no job ProvisionProject.
 *
 * Falhou no meio → desfaz só o que ESTE run criou (pasta, containers,
 * banco), nunca algo que já existia antes.
 */
class ProjectProvisioner
{
    public function __construct(
        private TemplateCatalog $templates,
        private LaravelStack $laravel,
        private ServiceDatabases $databases,
        private ServiceManager $services,
        private PortAllocator $ports,
        private ProjectOnboardingService $onboarding,
        private GitHubClient $github,
        private ComposeStack $compose,
        private NodeStack $node,
        private SetupSession $setup,
        private AndroidStack $android,
        private AndroidDevice $device,
    ) {}

    public function provision(ProjectProvision $provision): void
    {
        $run = new ProvisionRun($provision);
        $path = $provision->path;
        $createdDir = false;
        $dbs = []; // [ServiceDatabase, criado agora?] — principal + conexões extras
        $linked = [];
        $hasContainers = false;
        $android = null; // preset do AndroidStack, quando o repo é Android nativo

        $provision->update(['status' => 'running', 'error' => null]);

        try {
            $this->guardPath($path);

            if ($provision->source === 'ai') {
                $createdDir = true;
                $this->createWithAi($run, $provision, $path);

                return;
            }

            if ($provision->source === 'template') {
                $template = $this->templates->find($provision->template);
                $run->step("Criando a partir do template {$template['name']}");
                $createdDir = true;
                if ($template['stack'] === 'node') {
                    $this->node->scaffold($run, $template['create'], $path);
                } else {
                    $this->laravel->scaffold($run, $template['package'], $path);
                }
                $frontend = $template['frontend'];
            } else {
                $run->step("Clonando {$provision->repository}");
                $createdDir = true;
                $cloneAccount = $this->clone($run, $provision, $path);
                $frontend = LaravelStack::hasFrontend($path);
            }

            $vitePort = null;
            $claude = (bool) $provision->option('claude');
            $autoError = null;

            // "Claude configura": a tentativa automática abaixo é só o
            // ponto de partida — se falhar, o clone fica e o Claude
            // assume com o erro em mãos, em vez de desfazer tudo.
            try {
                if (LaravelStack::detect($path)) {
                    if ($frontend) {
                        $vitePort = $this->reservePort($provision);
                    }

                    $run->step('Docker (compose + override)');
                    $ownDockerfile = $this->laravel->ensureDockerFiles($run, $path, $provision->slug, $frontend);
                    if ($provision->source === 'template' && $frontend) {
                        $this->laravel->patchViteConfig($run, $path);
                    }
                    $this->laravel->ensureGitignore($path);

                    // Serviços escolhidos no formulário → variáveis do .env.
                    $env = [];
                    $database = $provision->option('database', 'sqlite');
                    if (is_numeric($database)) {
                        $service = Service::findOrFail((int) $database);
                        $run->step("Banco em {$service->name}");
                        $db = $dbs[] = $this->databases->create($service, $provision->slug);
                        $run->info(($db[1] ? 'Banco criado: ' : 'Banco já existia, reaproveitado: ').$db[0]->name);
                        $env += $this->services->connectionEnv($service, $db[0]);
                        $linked[] = [$service, $db[0]];

                        // Conexões extras do config/database.php (ex.: mysql_audit
                        // com DB_HOST_AUDIT…): banco próprio no mesmo serviço,
                        // senão ficam em 127.0.0.1 e a migration delas falha.
                        foreach (LaravelStack::extraConnections($path, $service->definition()['engine']) as $suffix => $keys) {
                            $extra = $dbs[] = $this->databases->create($service, "{$provision->slug}_{$suffix}");
                            $run->info("Banco da conexão extra ({$suffix}): {$extra[0]->name}");
                            $env += array_filter([
                                $keys['host'] ?? '' => $service->container,
                                $keys['port'] ?? '' => (string) $service->definition()['port'],
                                $keys['database'] ?? '' => $extra[0]->name,
                                $keys['username'] ?? '' => $extra[0]->username,
                                $keys['password'] ?? '' => $extra[0]->password,
                            ], fn ($value, $key) => $key !== '', ARRAY_FILTER_USE_BOTH);
                        }
                    }
                    foreach (['redis', 'mail'] as $kind) {
                        if ($id = $provision->option($kind)) {
                            $service = Service::findOrFail((int) $id);
                            $env += $this->services->connectionEnv($service);
                            $linked[] = [$service, null];
                        }
                    }

                    $this->laravel->writeEnv($run, $path, $provision->name, $provision->slug, $env, $database === 'sqlite', $vitePort);
                    $this->laravel->ensureComposeProfile($run, $path);
                    $this->laravel->writeOverride($run, $path, $provision->slug, $vitePort, $env);

                    if ($provision->source === 'template') {
                        $run->step('Git (commit inicial)');
                        $this->initialCommit($run, $path, $provision->template);
                    }

                    $hasContainers = true;
                    $this->laravel->boot($run, $path, $ownDockerfile, (bool) $provision->option('migrate', true));

                    $run->step('Conferindo pelo Traefik');
                    $this->laravel->healthCheck($run, $provision->slug);
                } elseif ($provision->option('android')) {
                    // Android nativo: build (Gradle); o emulador é criado depois, no preview.
                    $android = AndroidStack::detect($path)
                        ?? throw new RuntimeException('O repositório não parece Android nativo (settings.gradle + módulo com com.android.application).');

                    $run->step('Android (imagens + compose local)');
                    $this->android->setup($run, $this->compose, $path, $provision->slug, $android);

                    $hasContainers = true;
                    $this->compose->up($run, $path);
                } elseif ($compose = $provision->option('compose')) {
                    // Qualquer outra stack com compose: o que o formulário
                    // escolheu (arquivo, entrada, variáveis) vira override local.
                    $run->step('Docker (compose + override)');
                    $this->compose->setup($run, $path, $provision->slug, $compose['file'], $compose['web'], (int) $compose['port'], $compose['env'] ?? []);

                    $hasContainers = true;
                    $this->compose->up($run, $path);

                    $run->step('Conferindo pelo Traefik');
                    $this->laravel->healthCheck($run, $provision->slug, attempts: 40);
                } elseif ($node = $provision->option('node') ?? ($provision->source === 'template' ? NodeStack::detect($path) : null)) {
                    // Front/Node sem compose de dev: imagem do Node rodando o
                    // dev server do projeto (ou nginx pra HTML puro).
                    $run->step('Docker (compose local do Node)');
                    $this->node->setup($run, $this->compose, $path, $provision->slug, $node, $node['env'] ?? []);

                    if ($provision->source === 'template') {
                        $run->step('Git (commit inicial)');
                        $this->initialCommit($run, $path, $provision->template);
                    }

                    $hasContainers = true;
                    $this->compose->up($run, $path);

                    // 1ª subida instala as dependências antes do dev server.
                    $run->step('Conferindo pelo Traefik');
                    $this->laravel->healthCheck($run, $provision->slug, attempts: 100);
                } else {
                    $run->info('Não reconheci a stack (sem Laravel nem compose escolhido) — só registrando, sem subir containers.');
                }
            } catch (Throwable $e) {
                if (! $claude) {
                    throw $e;
                }

                $autoError = $e->getMessage();
                $run->info("\n⚠ Configuração automática falhou — o Claude assume daqui: {$autoError}");
            }

            $run->step('Registrando no Cockpit');
            $project = $this->onboarding->register($provision->name, $provision->slug, $path, $vitePort);
            foreach ($linked as [$service, $database]) {
                $this->services->link($project, $service, $database);
            }

            // Clone: o projeto fica com a conta do GitHub que enxerga o repo.
            $this->pinGitHubAccount($project, $cloneAccount ?? null);

            if ($android !== null) {
                $project->update(['stack' => AndroidStack::KEY]);
                $this->warmUpAndroid($run, $project);
            }

            if ($provision->source === 'template' && $provision->option('github.create')) {
                $run->step('Repositório no GitHub');
                $this->publishToGitHub($run, $path, $provision, $project);
            }

            if ($claude) {
                $run->step('Abrindo o Claude pra configurar');
                $this->setup->start($project, $autoError
                    ? 'O Cockpit tentou configurar sozinho e falhou com: '.Str::limit($autoError, 600)
                    : ($hasContainers ? 'O Cockpit já aplicou uma configuração automática e subiu os containers; confira se está tudo certo.' : 'O Cockpit não reconheceu a stack automaticamente.'));
            }

            $run->info("\n✓ Pronto — ".($hasContainers ? "http://{$provision->slug}.localhost" : $path));
            $run->flush();
            $provision->update(['status' => 'succeeded', 'step' => 'Pronto', 'project_id' => $project->id]);
        } catch (Throwable $e) {
            $run->info("\n✗ ".$e->getMessage());
            $run->step('Desfazendo');
            $this->rollback($run, $path, $createdDir, $hasContainers, $dbs);
            $run->flush();
            $provision->update(['status' => 'failed', 'error' => $e->getMessage()]);
        }
    }

    /**
     * 1º build com o emulador de pé: aquece o cache do Gradle e já deixa o
     * app aberto no preview. Falha aqui só avisa — o projeto está
     * configurado e o Claude corrige o build.
     */
    private function warmUpAndroid(ProvisionRun $run, Project $project): void
    {
        // Emulador só nasce quando a pessoa define a tela no preview: aqui
        // adianta o 1º build (dependências do Gradle).
        $run->step('Primeiro build (baixa as dependências do Gradle — demora)');
        $result = $this->device->build($project);
        $run->info(($result['ok'] ? 'Build ok. Defina a tela do emulador no preview.' : "⚠ Build falhou:\n").($result['ok'] ? '' : $result['output']));
    }

    /**
     * "Com IA": pasta vazia + git, registra e entrega pro Claude criar o
     * projeto no terminal (SetupSession::create). O resto acontece lá.
     */
    private function createWithAi(ProvisionRun $run, ProjectProvision $provision, string $path): void
    {
        $run->step('Pasta e git');
        File::ensureDirectoryExists($path);
        $run->run(['git', '-C', $path, 'init', '-b', 'main'], env: $this->gitEnv());
        LocalFiles::exclude($path, [...LocalFiles::IGNORES, '.env']);

        $run->step('Registrando no Cockpit');
        $project = $this->onboarding->register($provision->name, $provision->slug, $path);

        $run->step('Abrindo o Claude pra criar o projeto');
        $services = Service::whereIn('id', (array) $provision->option('services', []))->get()->all();
        foreach ($services as $service) {
            $this->services->link($project, $service);
        }
        $github = $provision->option('github.create')
            ? ['owner' => $provision->option('github.owner'), 'private' => (bool) $provision->option('github.private', true)]
            : null;
        // O Claude cria o repo com `gh` — o GH_TOKEN da sessão tem de ser da
        // conta dona do owner. Falha aqui (rede, token) só deixa a padrão.
        if ($github && $github['owner']) {
            $this->pinGitHubAccount($project, rescue(fn () => $this->github->accountForOwner($github['owner']), null));
        }
        $this->setup->create($project, (string) $provision->option('prompt'), $services, $github);

        $run->info("\n✓ Pronto — o Claude está criando o projeto no terminal do espaço.");
        $run->flush();
        $provision->update(['status' => 'succeeded', 'step' => 'Pronto', 'project_id' => $project->id]);
    }

    private function guardPath(string $path): void
    {
        $root = config('cockpit.projects_dir');

        if (! str_starts_with($path, $root.'/') || str_contains($path, '..') || substr_count(substr($path, strlen($root) + 1), '/') > 0) {
            throw new RuntimeException("Pasta precisa ficar direto dentro de {$root} (o único diretório montado nos containers).");
        }

        if (file_exists($path)) {
            throw new RuntimeException("Já existe {$path}.");
        }
    }

    /**
     * Porta do Vite reservada na própria linha do provisionamento — dois
     * "Novo projeto" em paralelo não pegam a mesma (o Project ainda não
     * existe pra PortAllocator enxergar).
     */
    private function reservePort(ProjectProvision $provision): int
    {
        return Cache::lock('project-port', 10)->block(10, function () use ($provision) {
            $reserved = ProjectProvision::query()
                ->whereIn('status', ['pending', 'running'])
                ->whereKeyNot($provision->id)
                ->get()
                ->map(fn ($p) => $p->option('vite_port'))
                ->filter()
                ->all();

            $port = $this->ports->allocate(PortAllocator::PROJECTS, $reserved);
            $provision->update(['options' => [...($provision->options ?? []), 'vite_port' => $port]]);

            return $port;
        });
    }

    /**
     * Repo do GitHub: clona por HTTPS com o token (o `app` não tem a
     * chave SSH do host) e acerta o origin (ver originFor).
     *
     * @return Integration|null conta do GitHub usada (ver cloneAccount)
     */
    private function clone(ProvisionRun $run, ProjectProvision $provision, string $path): ?Integration
    {
        $repository = $provision->repository;
        $branch = $provision->branch;
        $parsed = GitHubClient::parse($repository);
        $account = $this->cloneAccount($provision);
        [$url, $env] = $this->github->using($account)->cloneSpec($repository);

        $run->run(array_values(array_filter(['git', 'clone', $branch ? '--branch' : null, $branch, $url, $path])), timeout: 900, env: $env);

        if ($parsed) {
            $run->run(['git', '-C', $path, 'remote', 'set-url', 'origin', self::originFor($repository, $account)]);
        }

        return $account;
    }

    /**
     * Conta do GitHub do clone: a escolhida no filtro de repos do Novo
     * espaço; sem escolha, a que enxerga o repo (padrão primeiro).
     */
    public function cloneAccount(ProjectProvision $provision): ?Integration
    {
        $chosen = $provision->option('github.account');

        if ($chosen && ($account = Integration::query()->github()->find($chosen))) {
            return $account;
        }

        $parsed = GitHubClient::parse((string) $provision->repository);

        return $parsed ? rescue(fn () => $this->github->accountForRepository("{$parsed[0]}/{$parsed[1]}"), null) : null;
    }

    /**
     * `origin` de um repo do GitHub clonado/criado pelo Cockpit:
     * - URL SSH que o usuário deu (com alias do ~/.ssh/config ou não) fica
     *   como veio — é assim que ele escolhe a chave de cada conta;
     * - conta padrão (ou nenhuma): git@github.com, a chave SSH do host;
     * - outra conta: https — o `claude` do espaço autentica pelo token da
     *   conta do projeto (helper de credencial, ver agent-runner cleanEnv).
     */
    public static function originFor(string $repository, ?Integration $account): string
    {
        $repository = trim($repository);

        if (preg_match('~^(ssh://|[\w.-]+@[\w.-]+:)~', $repository)) {
            return $repository;
        }

        [$owner, $repo] = GitHubClient::parse($repository);

        return $account && ! $account->is(Integration::defaultGitHub())
            ? "https://github.com/{$owner}/{$repo}.git"
            : "git@github.com:{$owner}/{$repo}.git";
    }

    private function initialCommit(ProvisionRun $run, string $path, string $template): void
    {
        $env = $this->gitEnv();
        $identity = trim($run->run(['git', 'config', '--global', 'user.name'], env: $env, allowFailure: true, quiet: true)) !== ''
            ? []
            : ['-c', 'user.name=Cockpit', '-c', 'user.email=cockpit@localhost'];

        $run->run(['git', '-C', $path, 'init', '-b', 'main'], env: $env);
        $run->run(['git', '-C', $path, 'add', '-A'], env: $env);
        $run->run(['git', '-C', $path, ...$identity, 'commit', '-q', '-m', "chore: projeto criado a partir do template {$template}"], env: $env);
    }

    /**
     * Opcional e no fim: falhar aqui não desfaz o projeto (já funciona
     * local), só avisa.
     */
    private function publishToGitHub(ProvisionRun $run, string $path, ProjectProvision $provision, Project $project): void
    {
        try {
            $owner = $provision->option('github.owner') ?: $this->github->owners()[0];
            // Várias contas: cria e faz push pela conta dona do owner.
            $account = $this->github->accountForOwner($owner);
            $github = $this->github->using($account);
            $repo = $github->createRepository($owner, $provision->slug, (bool) $provision->option('github.private', true), $provision->name);
            $run->info("Criado {$repo['full_name']}");
            $this->pinGitHubAccount($project, $account);

            $env = [...$this->gitEnv(), ...$github->gitAuthEnv()];
            $run->run(['git', '-C', $path, 'push', "https://github.com/{$repo['full_name']}.git", 'HEAD:refs/heads/main'], timeout: 300, env: $env);
            // Mesma regra do clone: conta padrão por SSH, outra conta por https.
            $run->run(['git', '-C', $path, 'remote', 'add', 'origin', self::originFor($repo['full_name'], $account)]);
            $run->run(['git', '-C', $path, 'update-ref', 'refs/remotes/origin/main', 'HEAD']);
            $run->run(['git', '-C', $path, 'branch', '--set-upstream-to=origin/main', 'main']);
        } catch (Throwable $e) {
            $run->info('⚠ GitHub: '.$e->getMessage().' — projeto local criado normalmente.');
        }
    }

    /** Fixa a conta do GitHub no projeto só quando não é a padrão (null já segue a padrão). */
    private function pinGitHubAccount(Project $project, ?Integration $account): void
    {
        if ($account && ! $account->is(Integration::defaultGitHub())) {
            $project->update(['github_integration_id' => $account->id]);
        }
    }

    /**
     * ~/.gitconfig do host (montado read-only no `app`) — commit sai com
     * o seu nome/email, não "www-data".
     *
     * @return array<string, string>
     */
    private function gitEnv(): array
    {
        $gitconfig = config('cockpit.host_home').'/.gitconfig';

        return is_readable($gitconfig) ? ['GIT_CONFIG_GLOBAL' => $gitconfig] : [];
    }

    /**
     * Cada passo isolado: um que falha/estoura timeout não impede os
     * outros nem troca o erro original do run pelo erro do rollback.
     */
    /**
     * @param  array{0: ServiceDatabase, 1: bool}|null  $db
     */
    /**
     * @param  array<int, array{0: ServiceDatabase, 1: bool}>  $dbs
     */
    private function rollback(ProvisionRun $run, string $path, bool $createdDir, bool $hasContainers, array $dbs): void
    {
        $steps = [];

        if ($hasContainers && is_dir($path)) {
            $steps[] = fn () => $this->compose->teardown($run, $path);
        }

        foreach ($dbs as [$database, $created]) {
            if ($created) {
                $steps[] = fn () => $this->databases->drop($database);
            }
        }

        if ($createdDir && is_dir($path)) {
            $steps[] = fn () => $this->removeDir($run, $path);
        }

        foreach ($steps as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $run->info('⚠ Desfazer: '.$e->getMessage());
            }
        }
    }

    /**
     * guardPath() já garantiu que é pasta direta de projects_dir criada
     * por este run. Primeiro pelo próprio PHP (clone recém-feito é todo
     * nosso); container root só pro que composer/npm deixaram como root.
     * Container com nome: se o `docker run` travar (WSL às vezes não
     * reporta a saída do container), dá pra matar em vez de deixar órfão.
     */
    private function removeDir(ProvisionRun $run, string $path): void
    {
        File::deleteDirectory($path);

        if (! is_dir($path)) {
            return;
        }

        $name = 'cockpit-rollback-'.substr(md5($path.microtime()), 0, 8);

        try {
            $run->run(['docker', 'run', '--rm', '--name', $name, '-v', dirname($path).':/parent', 'alpine', 'rm', '-rf', '/parent/'.basename($path)], timeout: 120, allowFailure: true);
        } finally {
            $run->run(['docker', 'rm', '-f', $name], allowFailure: true, quiet: true);
        }

        if (is_dir($path)) {
            $run->info("⚠ {$path} não foi apagada — remova manualmente.");
        }
    }
}
