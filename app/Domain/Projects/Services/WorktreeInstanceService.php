<?php

namespace App\Domain\Projects\Services;

use App\Domain\Projects\Provisioning\ProvisionRun;
use App\Models\Project;
use App\Models\ProjectProvision;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Nova instância" / "Encerrar instância" — the only place in Cockpit
 * that writes into a project's world (creates folders, containers,
 * branches) rather than just observing it. That's a deliberate,
 * explicit exception to "Cockpit nunca configura nada sozinho" (Fase 1):
 * this only runs when you click the button, and it replicates the exact
 * override pattern you already hand-validated for the parent project —
 * see app/Domain/Projects/README.md.
 */
class WorktreeInstanceService
{
    public function __construct(
        private PortAllocator $ports,
        private ProjectOnboardingService $onboarding,
    ) {}

    /** @return array{name: string, slug: string, path: string, branch: string} */
    public function plan(Project $project, ?string $name, ?string $base, bool $existing): array
    {
        if ($project->is_worktree) {
            throw new RuntimeException('Instâncias não podem ter sub-instâncias — crie a partir do projeto principal.');
        }

        // Cada instância precisaria de emulador próprio (mesmo applicationId
        // no mesmo aparelho brigaria) — ver docs/plano-android-nativo.md, R9.
        if ($project->isAndroid()) {
            throw new RuntimeException('Instância de projeto Android ainda não é suportada: o emulador é um só por projeto.');
        }

        if ($existing && $base === null) {
            throw new RuntimeException('Escolha a branch existente.');
        }

        // No $base = git's own default: whatever commit the parent's
        // folder is on right now (not necessarily main).
        if ($base !== null && ! $this->refExists($project->path, $base)) {
            throw new RuntimeException("Branch \"{$base}\" não existe em {$project->path}.");
        }

        // Existing-branch mode: name is optional, the branch's own name
        // is a fine default for the folder/subdomain.
        $branch = $existing ? $this->localBranchName($project->path, $base) : null;
        $name = Str::slug($name ?: str_replace('/', '-', (string) $branch));

        if ($name === '') {
            throw new RuntimeException('Nome inválido.');
        }

        $instanceSlug = "{$project->slug}-{$name}";
        $branch ??= "feature/{$name}";
        $instancePath = dirname($project->path).'/'.$instanceSlug;

        return ['name' => $name, 'slug' => $instanceSlug, 'path' => $instancePath, 'branch' => $branch];
    }

    public function create(Project $project, ?string $name, ?string $base = null, bool $existing = false, ?ProvisionRun $progress = null): Project
    {
        ['name' => $name, 'slug' => $instanceSlug, 'path' => $instancePath, 'branch' => $branch] = $this->plan($project, $name, $base, $existing);

        if (is_dir($instancePath)) {
            throw new RuntimeException("Já existe uma pasta em {$instancePath}.");
        }

        if (! $existing && $this->refExists($project->path, "refs/heads/{$branch}")) {
            throw new RuntimeException("A branch \"{$branch}\" já existe. Selecione \"Usar branch existente\" para abrir uma frente nela ou escolha outro nome.");
        }

        // A page reload mid-creation (minutes of composer/npm install)
        // must not kill this halfway and strand a worktree + containers.
        ignore_user_abort(true);

        $createdBranch = false;
        $progress?->step('Criando worktree');

        if (! $existing) {
            // --no-track: with a remote base (origin/foo) git would otherwise
            // set feature/{name}'s upstream to origin/foo — a plain `git
            // pull`/`push` in the instance would then target the base branch.
            $this->run(array_filter(['git', '-C', $project->path, 'worktree', 'add', '--no-checkout', '--no-track', $instancePath, '-b', $branch, $base]));
            $createdBranch = true;
        } elseif ($this->refExists($project->path, "refs/heads/{$branch}")) {
            // Git itself refuses if the branch is already checked out in
            // another worktree (the parent's folder included) — that
            // message comes through as-is.
            $this->run(['git', '-C', $project->path, 'worktree', 'add', '--no-checkout', $instancePath, $branch]);
        } else {
            // Remote-only branch: create the local one tracking it, same
            // as a plain `git checkout foo` would.
            $this->run(['git', '-C', $project->path, 'worktree', 'add', '--no-checkout', '--track', '-b', $branch, $instancePath, $base]);
            $createdBranch = true;
        }

        $instance = null;

        try {
            // Keep the worktree registered while Git populates it so the
            // rollback can remove a partial checkout if this step times out.
            $this->run(['git', '-C', $instancePath, 'reset', '--hard', 'HEAD'], timeout: 300);

            // Row created up front (not after the slow part) so the port
            // is reserved in the DB right away — a second "Nova
            // instância" fired meanwhile (e.g. after a page reload) used
            // to get the same port, since the row only appeared at the
            // very end. Lock covers allocate+insert as one step.
            $instance = Cache::lock('worktree-instance-port', 10)->block(10, fn () => Project::create([
                'parent_project_id' => $project->id,
                'name' => "{$project->name} — {$name}",
                'slug' => $instanceSlug,
                'path' => $instancePath,
                'branch' => $branch,
                'is_worktree' => true,
                'vite_port' => $this->ports->allocate(PortAllocator::INSTANCES),
            ]));

            // Laravel: app + node (Vite) com porta própria. Outras stacks
            // (NodeStack, compose genérico): o dev server fica dentro do
            // container, atrás do Traefik — só muda o host.
            $laravel = is_file("{$project->path}/artisan");

            $this->writeOverride($project->path, $instancePath, $instanceSlug, $laravel ? $instance->vite_port : null);
            $this->copyEnvFile($project->path, $instancePath);
            $this->copyClaudeSettings($project->path, $instancePath);
            $this->copyCockpitLocalFiles($project->path, $instancePath);

            $progress?->step('Subindo containers');
            $this->run(['docker', 'compose', 'up', '-d', '--build'], cwd: $instancePath, timeout: 300);
            if ($laravel) {
                $this->installDependencies($instancePath, $progress);
            }
        } catch (Throwable $e) {
            $this->rollback($project, $instancePath, $createdBranch ? $branch : null, $instance);

            throw $e;
        }

        return $instance;
    }

    /**
     * Failed create() → undo everything it did, so a retry starts clean
     * (before this, a failure left the worktree folder, the branch and
     * half-up containers behind — the retry then tripped over "pasta já
     * existe" or a port its orphaned node container still held).
     * Best-effort: each step tolerates failure, the original error is
     * what gets reported. The branch only goes if create() made it.
     */
    private function rollback(Project $parent, string $instancePath, ?string $createdBranch, ?Project $instance): void
    {
        if (is_dir($instancePath)) {
            if ($instance !== null) {
                $this->teardownContainers($instancePath);
                $this->reclaimOwnership($instancePath);
            }

            $this->run(['git', '-C', $parent->path, 'worktree', 'remove', '--force', $instancePath], timeout: 300, allowFailure: true);
        }

        $this->run(['git', '-C', $parent->path, 'worktree', 'prune'], allowFailure: true);

        if ($createdBranch !== null) {
            $this->run(['git', '-C', $parent->path, 'branch', '-D', $createdBranch], allowFailure: true);
        }

        $instance?->delete();
    }

    /**
     * Containers, the compose network and the instance's OWN volumes
     * (named after its folder, so never the parent's) — a fresh
     * instance's volumes hold nothing worth keeping, and left behind
     * they pile up per create/destroy cycle. --remove-orphans also
     * catches `run --rm` leftovers from installDependencies().
     */
    private function teardownContainers(string $instancePath): void
    {
        $this->run(['docker', 'compose', 'down', '-v', '--remove-orphans'], cwd: $instancePath, timeout: 120, allowFailure: true);
    }

    /**
     * What the "Branch base" select in "Nova instância" offers: local
     * branches first, then remote-tracking ones (as of the last fetch —
     * nothing here fetches). `current` is null on a detached HEAD.
     * `checkedOut` = branches some worktree (parent's folder included)
     * already has — git won't check those out a second time, so they
     * can't be picked in "usar branch existente" mode.
     *
     * @return array{current: ?string, all: array<int, string>, local: array<int, string>, checkedOut: array<int, string>}
     */
    public function baseBranches(Project $project): array
    {
        // Um for-each-ref só: "*" marca a atual, o prefixo separa local/remota.
        $refs = Process::run(SafeSubprocessEnv::wrap([
            'git', '-C', $project->path, 'for-each-ref', '--format=%(HEAD)%(refname)', 'refs/heads', 'refs/remotes',
        ]));
        $worktrees = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $project->path, 'worktree', 'list', '--porcelain']));
        preg_match_all('#^branch refs/heads/(.+)$#m', $worktrees->output(), $matches);

        $current = null;
        $all = [];
        $local = [];

        foreach (preg_split('/\R/', trim($refs->output())) as $line) {
            $ref = substr($line, 1);
            $isLocal = str_starts_with($ref, 'refs/heads/');
            $name = preg_replace('#^refs/(heads|remotes)/#', '', $ref);

            // "origin/HEAD" só aponta pra default do remoto.
            if ($name === '' || str_ends_with($name, '/HEAD')) {
                continue;
            }

            $all[] = $name;
            if ($isLocal) {
                $local[] = $name;
            }
            if ($line[0] === '*') {
                $current = $name;
            }
        }

        return [
            'current' => $current,
            'all' => $all,
            'local' => $local,
            'checkedOut' => $matches[1],
        ];
    }

    /**
     * $ref as picked in the form → the local branch it means: itself if
     * it's a local branch, otherwise the remote-tracking ref minus its
     * remote ("origin/feat/x" → "feat/x").
     */
    private function localBranchName(string $projectPath, string $ref): string
    {
        if ($this->refExists($projectPath, "refs/heads/{$ref}")) {
            return $ref;
        }

        return Str::after($ref, '/');
    }

    /**
     * Read live from git, not `projects.branch` — that column is only
     * what the branch was when the row was created, and you `git
     * checkout` from the terminal all the time. Detached HEAD → short
     * sha; null only if the folder isn't a git repo at all.
     */
    public function currentBranch(Project $project): ?string
    {
        $branch = trim(Process::run(SafeSubprocessEnv::wrap(['git', '-C', $project->path, 'branch', '--show-current']))->output());

        if ($branch !== '') {
            return $branch;
        }

        $sha = trim(Process::run(SafeSubprocessEnv::wrap(['git', '-C', $project->path, 'rev-parse', '--short', 'HEAD']))->output());

        return $sha !== '' ? "({$sha})" : null;
    }

    /**
     * The branch switcher in the terminal page's header. Plain `git
     * switch`, never forced: uncommitted changes ride along when they
     * don't conflict, and git refuses outright when they would — that
     * message (or "already used by worktree at…") is shown as-is.
     *
     * @throws RuntimeException
     */
    public function switchBranch(Project $project, string $ref): void
    {
        if (! $this->refExists($project->path, $ref)) {
            throw new RuntimeException("Branch \"{$ref}\" não existe em {$project->path}.");
        }

        $branch = $this->localBranchName($project->path, $ref);

        $this->run($this->refExists($project->path, "refs/heads/{$branch}")
            ? ['git', '-C', $project->path, 'switch', $branch]
            : ['git', '-C', $project->path, 'switch', '--track', '-c', $branch, $ref]);

        // destroy()'s merge check reads this column.
        $project->update(['branch' => $branch]);
    }

    private function refExists(string $projectPath, string $ref): bool
    {
        return Process::run(SafeSubprocessEnv::wrap([
            'git', '-C', $projectPath, 'rev-parse', '--verify', '--quiet', "{$ref}^{commit}",
        ]))->successful();
    }

    /**
     * @throws RuntimeException if the branch isn't merged and $confirmed
     *                          is false — message is meant to be shown back to the user
     *                          as a "tem certeza?" prompt, not a hard error.
     */
    public function destroy(Project $instance, bool $confirmed = false): void
    {
        if (! $instance->is_worktree || ! $instance->parent_project_id) {
            throw new RuntimeException('Isso não é uma instância — só instâncias podem ser encerradas.');
        }

        $parent = $instance->parent;

        if (is_dir($instance->path)) {
            if (! $confirmed) {
                $status = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $instance->path, 'status', '--porcelain']));
                if (! $status->successful() || trim($status->output()) !== '') {
                    throw new RuntimeException('A frente pode ter alterações locais. Salve as alterações ou confirme que deseja descartá-las.');
                }

                if (! $this->isMerged($parent->path, $instance->branch)) {
                    throw new RuntimeException("A branch \"{$instance->branch}\" ainda não foi integrada à main. Confirme para encerrar a frente.");
                }
            }

            $this->teardownContainers($instance->path);
            $this->reclaimOwnership($instance->path);
            $this->run(['git', '-C', $parent->path, 'worktree', 'remove', '--force', $instance->path], timeout: 300);
        }

        $this->releaseBranch($parent, $instance);
        $instance->delete();
    }

    private function releaseBranch(Project $parent, Project $instance): void
    {
        $branch = $instance->branch;
        $name = Str::after($instance->slug, "{$parent->slug}-");
        $provision = ProjectProvision::where('source', 'worktree')->where('project_id', $instance->id)->first();

        if ($branch !== "feature/{$name}" || $provision?->option('existing')
            || ! $this->refExists($parent->path, "refs/heads/{$branch}")
            || in_array($branch, $this->baseBranches($parent)['checkedOut'], true)) {
            return;
        }

        if ($this->isMerged($parent->path, $branch)) {
            $deleted = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $parent->path, 'branch', '-d', '--', $branch]));
            if ($deleted->successful()) {
                return;
            }
        }

        // Preserve commits and reflog while freeing the original name.
        $archive = "archive/cockpit/{$instance->id}-{$name}";
        $this->run(['git', '-C', $parent->path, 'branch', '-m', '--', $branch, $archive]);
    }

    /**
     * `composer install`/`npm install` in installDependencies() run
     * inside the INSTANCE'S OWN app/node containers — whatever user
     * those containers default to, which for a project whose Dockerfile
     * doesn't happen to align its container user with the host uid (not
     * every project does) is root.
     * Confirmed hitting this for real: `git worktree remove` then fails
     * with a plain filesystem permission denied, which `--force` can't
     * route around (that flag overrides git's OWN safety checks about
     * untracked/modified files, not OS-level file permissions). A
     * throwaway root container can restore ownership before removal.
     * Skip files already owned by the host user to avoid rewriting
     * metadata for every dependency.
     */
    private function reclaimOwnership(string $path): void
    {
        $this->run([
            'docker', 'run', '--rm', '-v', "{$path}:/target", 'alpine',
            'find', '/target', '(', '!', '-user', '1000', '-o', '!', '-group', '1000', ')',
            '-exec', 'chown', '-h', '1000:1000', '{}', '+',
        ], timeout: 300, allowFailure: true);
    }

    private function isMerged(string $parentPath, ?string $branch): bool
    {
        return $branch !== null && Process::run(SafeSubprocessEnv::wrap([
            'git', '-C', $parentPath, 'merge-base', '--is-ancestor', "refs/heads/{$branch}", 'refs/heads/main',
        ]))->successful();
    }

    /**
     * `vendor/` and `node_modules/` are gitignored, same reasoning as
     * `.env`/the override — a fresh worktree checkout doesn't have them,
     * and without them `app` just serves a fatal "vendor/autoload.php
     * not found" and `node` exits immediately (`npm run dev` with no
     * vite installed). Confirmed testing this for real: without this
     * step "Nova instância" leaves you a container that's up but not
     * actually working.
     *
     * `node` needs `run --rm` (one-off container), not `exec` — its
     * default command already exited (127) before this ever runs, and
     * `exec` requires a running container. Restarted afterwards so
     * `npm run dev` gets a real shot with node_modules in place.
     */
    private function installDependencies(string $instancePath, ?ProvisionRun $progress): void
    {
        // 600s not 300: a cold composer/npm install with no cache (the
        // normal case for a brand new worktree) genuinely took longer
        // than 300s testing this for real — not stuck, just slow.
        $progress?->step('Instalando dependências PHP');
        $this->run(['docker', 'compose', 'exec', '-T', 'app', 'composer', 'install'], cwd: $instancePath, timeout: 600);
        $progress?->step('Instalando dependências do frontend');
        $this->run(['docker', 'compose', 'run', '--rm', '-T', '--interactive=false', 'node', 'npm', 'install'], cwd: $instancePath, timeout: 600);
        $progress?->step('Subindo o servidor de desenvolvimento');
        $this->run(['docker', 'compose', 'up', '-d', 'node'], cwd: $instancePath, timeout: 60);

        // Apache in a project's OWN container often runs as *that*
        // project's own www-data, which — unlike Cockpit's own
        // Dockerfile — isn't necessarily aligned to the host uid. Confirmed hitting
        // this for real: composer install's cache/package-discovery
        // files land owned by root, git-worktree-checked-out files by
        // the host uid, and Apache's actual runtime user is neither —
        // it can't write sessions/cache/views/logs at all, which fails
        // so early nothing gets logged anywhere: silent 500, empty body,
        // no clue in any log file. `chmod 777` is blunt, but this is a
        // local, gitignored, throwaway runtime-cache directory on a
        // personal dev machine — matches the risk level, not a
        // production concern.
        $this->run(['docker', 'compose', 'exec', '-T', 'app', 'chmod', '-R', '777', 'storage', 'bootstrap/cache'], cwd: $instancePath, timeout: 30, allowFailure: true);
    }

    /**
     * Copies the parent's docker-compose.override.yml (gitignored, so
     * `git worktree add` never brings it along on its own) and rewrites
     * just what needs to differ: the Traefik router/service name (found
     * dynamically — projects don't all name it after their own slug,
     * e.g. "web" in a project called "shop"), the host rule, and the Vite port.
     * String substitution, not a YAML parse/re-emit:
     * Docker Compose's `!reset`/`!override` are custom tags most YAML
     * libraries choke on, and this only ever needs to touch known,
     * narrow patterns — not restructure the file.
     */
    private function writeOverride(string $projectPath, string $instancePath, string $instanceSlug, ?int $vitePort): void
    {
        $source = $projectPath.'/docker-compose.override.yml';

        if (! is_readable($source)) {
            throw new RuntimeException("Projeto principal não tem docker-compose.override.yml em {$source} — nada pra copiar.");
        }

        // Some parents' overrides are CRLF (edited on Windows) — the
        // `\n`-anchored patterns below silently match nothing otherwise.
        $content = str_replace("\r\n", "\n", file_get_contents($source));

        if (preg_match('/traefik\.http\.routers\.([a-zA-Z0-9_-]+)\.rule=/', $content, $m)) {
            $content = str_replace($m[1], $instanceSlug, $content);
        }

        $content = preg_replace('/Host\(`[^`]+\.localhost`\)/', "Host(`{$instanceSlug}.localhost`)", $content);

        // Vite port: SAME number on both sides, and vite itself forced
        // onto it via CLI flag. Mapping only the host side (vitePort:5174)
        // looked right but never worked: laravel-vite-plugin writes
        // `public/hot` with vite's OWN listening port, and HMR's
        // clientPort defaults to it too — so the browser was sent to
        // localhost:5174 (nothing there, or worse, the PARENT's vite).
        // `--port` on the CLI beats `server.port` in vite.config, so this
        // works without touching each project's config. VITE_HOST_PORT
        // is for configs that already read it for origin/clientPort
        // — otherwise they'd keep pointing at their default.
        // The parent's own `node` override block (if any — in practice
        // just its ports) is dropped and replaced wholesale.
        if ($vitePort === null) {
            file_put_contents($instancePath.'/docker-compose.override.yml', $content);

            return;
        }

        $content = preg_replace('/^( *)node:[ \t]*\n(?:\1[ \t]+.*\n|[ \t]*\n)*/m', '', $content);
        $content = preg_replace(
            '/^services:[ \t]*\n/m',
            "services:\n".
            "  node:\n".
            "    ports: !override\n".
            "      - \"{$vitePort}:{$vitePort}\"\n".
            "    environment:\n".
            "      VITE_HOST_PORT: \"{$vitePort}\"\n".
            "    command: [\"npm\", \"run\", \"dev\", \"--\", \"--port\", \"{$vitePort}\", \"--strictPort\"]\n\n",
            $content,
            1
        );

        file_put_contents($instancePath.'/docker-compose.override.yml', $content);
    }

    /**
     * `.claude/` é gitignored na maioria dos projetos → o worktree nasce
     * sem ele. Copia as configs do principal (permissões já concedidas
     * etc.) e garante os hooks do Cockpit — sem eles o status da frente
     * (Em execução / Aguardando revisão) nunca chega no Cockpit.
     */
    private function copyClaudeSettings(string $projectPath, string $instancePath): void
    {
        foreach (['settings.json', 'settings.local.json'] as $file) {
            $from = "{$projectPath}/.claude/{$file}";
            $to = "{$instancePath}/.claude/{$file}";

            if (is_file($from) && ! is_file($to)) {
                @mkdir(dirname($to), 0755, true);
                copy($from, $to);
            }
        }

        try {
            $this->onboarding->installHooks($instancePath);
        } catch (RuntimeException $e) {
            // settings.json inválido no principal: a frente sobe igual, só sem status.
            Log::warning('Hooks do Cockpit não instalados na frente.', ['path' => $instancePath, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Arquivos locais que o override do principal monta (wrapper do Vite
     * — ver LaravelStack::viteWrapper). Ficam fora do git, então o
     * worktree nasce sem eles e o Docker montaria uma pasta no lugar.
     */
    private function copyCockpitLocalFiles(string $projectPath, string $instancePath): void
    {
        $files = [...glob("{$projectPath}/vite.config.cockpit.*") ?: [], ...glob("{$projectPath}/vite.config.project.*") ?: []];

        foreach ($files as $from) {
            $to = $instancePath.'/'.basename($from);

            if (! is_file($to)) {
                copy($from, $to);
            }
        }
    }

    /**
     * `.env` is gitignored same as the override — `git worktree add`
     * never brings it. Confirmed testing this for real: without it,
     * `docker compose up --build` on the copy fails outright (its own
     * Dockerfile build args — WWWUSER etc. — come from `.env`, blank
     * without it). Copied as-is, no rewriting: the instance shares the
     * parent's DB/infra config on purpose, same underlying app.
     */
    private function copyEnvFile(string $projectPath, string $instancePath): void
    {
        $source = $projectPath.'/.env';

        if (! is_readable($source)) {
            throw new RuntimeException("Projeto principal não tem .env em {$source} — nada pra copiar.");
        }

        copy($source, $instancePath.'/.env');
    }

    /**
     * @param  array<int, string>  $command
     */
    private function run(array $command, ?string $cwd = null, int $timeout = 60, bool $allowFailure = false): void
    {
        // See SafeSubprocessEnv — without this, Cockpit's own .env vars
        // (DB_USERNAME etc.) leak into whatever `docker compose` reads
        // for the TARGET project's own ${VAR} substitution. Runs for git
        // commands too here, harmless for those (PATH+HOME is all git
        // needs for a local worktree operation).
        try {
            $result = Process::timeout($timeout)
                ->when($cwd, fn ($p) => $p->path($cwd))
                ->run(SafeSubprocessEnv::wrap($command));
        } catch (ProcessTimedOutException $e) {
            if (! $allowFailure) {
                throw $e;
            }

            Log::warning('Tempo limite excedido na limpeza da frente.', ['command' => $command, 'path' => $cwd]);

            return;
        }

        if (! $result->successful() && ! $allowFailure) {
            throw new RuntimeException(
                'Comando falhou: '.implode(' ', $command)."\n".$result->errorOutput()
            );
        }
    }
}
