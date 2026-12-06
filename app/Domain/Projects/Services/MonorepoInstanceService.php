<?php

namespace App\Domain\Projects\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Frente de trabalho no espaço monorepo: uma pasta nova ao lado da raiz
 * com um git worktree de cada repositório escolhido, todos na mesma
 * branch nova saindo do padrão do remoto (origin/main). O Claude da frente
 * trabalha na raiz dela, como no espaço, num processo à parte (o
 * agent-runner aceita um por pasta) — é o que dá chats em paralelo.
 *
 * Diferente da frente de repositório comum (WorktreeInstanceService):
 * sem container nem porta (o monorepo não tem override; o Mentor sobe
 * pelo start.sh). Leva o que o git não traz e o Claude precisa: os .env
 * fora do git e o vendor/ de cada repositório, e da raiz os arquivos
 * soltos (CLAUDE.md...) e o .claude/ inteiro. O node_modules/ não (pesado;
 * instala quando precisar), nem as outras pastas da raiz (o Claude lê do
 * espaço pelo caminho absoluto). Sem symlink: quebra no Windows.
 */
class MonorepoInstanceService
{
    public function __construct(
        private MonorepoService $monorepo,
        private ProjectOnboardingService $onboarding,
    ) {}

    /**
     * @param  list<string>  $repos
     *
     * @throws RuntimeException mensagem pra mostrar no formulário
     */
    public function create(Project $project, string $name, array $repos): Project
    {
        if ($project->is_worktree) {
            throw new RuntimeException('Instâncias não podem ter sub-instâncias — crie a partir do projeto principal.');
        }

        $available = $this->monorepo->sourceRepos($project);
        $unknown = array_diff($repos, $available);
        if ($repos === [] || $unknown !== []) {
            throw new RuntimeException($repos === [] ? 'Marque pelo menos um repositório.' : 'Repositório fora do espaço: '.implode(', ', $unknown).'.');
        }

        $name = Str::slug($name);
        if ($name === '') {
            throw new RuntimeException('Nome inválido.');
        }

        $root = rtrim($project->path, '/');
        $slug = "{$project->slug}-{$name}";
        $branch = "feature/{$name}";
        $instancePath = dirname($root).'/'.$slug;

        if (file_exists($instancePath)) {
            throw new RuntimeException("Já existe uma pasta em {$instancePath}.");
        }

        ignore_user_abort(true);

        /** @var list<string> $created repositórios com worktree e branch criados */
        $created = [];
        $instance = null;

        try {
            mkdir($instancePath, 0755, true);

            foreach ($repos as $repo) {
                $repoPath = "{$root}/{$repo}";
                $this->run(['git', '-C', $repoPath, 'fetch', '--quiet', 'origin'], allowFailure: true);
                $this->run(array_values(array_filter(['git', '-C', $repoPath, 'worktree', 'add', '--no-track', "{$instancePath}/{$repo}", '-b', $branch, $this->baseRef($repoPath)])));
                $created[] = $repo;

                $this->copyUntrackedEnv($repoPath, "{$instancePath}/{$repo}");
                if (is_dir("{$repoPath}/vendor")) {
                    $this->run(['cp', '-a', "{$repoPath}/vendor", "{$instancePath}/{$repo}/vendor"], timeout: 600);
                }
            }

            $this->copyRoot($root, $instancePath);

            $instance = Project::create([
                'parent_project_id' => $project->id,
                'name' => "{$project->name} — {$name}",
                'slug' => $slug,
                'path' => $instancePath,
                'branch' => $branch,
                'is_worktree' => true,
            ]);
        } catch (Throwable $e) {
            $this->rollback($root, $instancePath, $created, $branch, $instance);

            throw $e;
        }

        return $instance;
    }

    /**
     * @throws RuntimeException sem $confirmed, se algum repositório tem
     *                          commit fora do padrão do remoto, depois de
     *                          buscar ("tem certeza?")
     */
    public function destroy(Project $instance, bool $confirmed = false): void
    {
        $root = rtrim($instance->parent->path, '/');
        $repos = $this->monorepo->repoNames($instance);

        if (! $confirmed) {
            // O PR é mergeado no GitHub: sem buscar, o origin/main local não sabe.
            foreach ($repos as $repo) {
                $this->run(['git', '-C', "{$root}/{$repo}", 'fetch', '--quiet', 'origin'], allowFailure: true);
            }
            $pending = array_values(array_filter($repos, fn (string $repo) => ! $this->isMerged("{$root}/{$repo}", $instance->branch)));
            if ($pending !== []) {
                throw new RuntimeException(
                    "A branch \"{$instance->branch}\" ainda não foi mergeada em: ".implode(', ', $pending).'. Encerrar mesmo assim vai deixar esse trabalho pra trás — confirme se é isso mesmo.'
                );
            }
        }

        foreach ($repos as $repo) {
            $this->run(['git', '-C', "{$root}/{$repo}", 'worktree', 'remove', '--force', "{$instance->path}/{$repo}"]);
            $this->run(['git', '-C', "{$root}/{$repo}", 'worktree', 'prune'], allowFailure: true);
        }

        $this->deleteDirectory($instance->path);
        $instance->delete();
    }

    /** Padrão do remoto (origin/HEAD → origin/main); sem remoto, null = o HEAD do repositório. */
    private function baseRef(string $repoPath): ?string
    {
        $result = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $repoPath, 'rev-parse', '--abbrev-ref', '--verify', '--quiet', 'origin/HEAD']));
        $ref = trim($result->output());

        return $result->successful() && $ref !== '' ? $ref : null;
    }

    /** A branch da frente já está no padrão do remoto (ou no HEAD do repositório, sem remoto)? */
    private function isMerged(string $repoPath, string $branch): bool
    {
        $result = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $repoPath, 'merge-base', '--is-ancestor', $branch, $this->baseRef($repoPath) ?? 'HEAD']));

        return $result->successful();
    }

    /** `.env`, `.env.local`... da raiz do repositório que o git não versiona. */
    private function copyUntrackedEnv(string $repoPath, string $worktreePath): void
    {
        foreach (glob("{$repoPath}/.env*") ?: [] as $file) {
            $base = basename($file);
            $tracked = Process::run(SafeSubprocessEnv::wrap(['git', '-C', $repoPath, 'ls-files', '--error-unmatch', '--', $base]))->successful();

            if (is_file($file) && ! $tracked) {
                copy($file, "{$worktreePath}/{$base}");
            }
        }
    }

    /** Arquivos soltos da raiz e o .claude/ inteiro, com os hooks do Cockpit. */
    private function copyRoot(string $root, string $instancePath): void
    {
        foreach (scandir($root) ?: [] as $entry) {
            if (is_file("{$root}/{$entry}")) {
                copy("{$root}/{$entry}", "{$instancePath}/{$entry}");
            }
        }

        if (is_dir("{$root}/.claude")) {
            $this->run(['cp', '-a', "{$root}/.claude", "{$instancePath}/.claude"]);
        }

        try {
            $this->onboarding->installHooks($instancePath);
        } catch (RuntimeException $e) {
            // settings.json inválido na raiz: a frente sobe igual, só sem status.
            Log::warning('Hooks do Cockpit não instalados na frente.', ['path' => $instancePath, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Falha no meio: desfaz tudo, pra tentar de novo do zero. Só as
     * branches que esta frente criou (o worktree add falha antes de criar
     * a branch se ela já existe).
     *
     * @param  list<string>  $created
     */
    private function rollback(string $root, string $instancePath, array $created, string $branch, ?Project $instance): void
    {
        foreach ($created as $repo) {
            $this->run(['git', '-C', "{$root}/{$repo}", 'worktree', 'remove', '--force', "{$instancePath}/{$repo}"], allowFailure: true);
            $this->run(['git', '-C', "{$root}/{$repo}", 'worktree', 'prune'], allowFailure: true);
            $this->run(['git', '-C', "{$root}/{$repo}", 'branch', '-D', $branch], allowFailure: true);
        }

        $this->deleteDirectory($instancePath);
        $instance?->delete();
    }

    private function deleteDirectory(string $path): void
    {
        if (is_dir($path)) {
            $this->run(['rm', '-rf', $path], timeout: 600, allowFailure: true);
        }
    }

    /** @param  list<string>  $command */
    private function run(array $command, int $timeout = 120, bool $allowFailure = false): void
    {
        $result = Process::timeout($timeout)->run(SafeSubprocessEnv::wrap($command));

        if (! $result->successful() && ! $allowFailure) {
            throw new RuntimeException('Comando falhou: '.implode(' ', $command)."\n".$result->errorOutput());
        }
    }
}
