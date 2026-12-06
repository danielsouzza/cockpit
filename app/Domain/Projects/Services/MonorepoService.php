<?php

namespace App\Domain\Projects\Services;

use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

/**
 * Espaço monorepo: projeto cuja pasta não é um repositório (sem `.git` na
 * raiz) e tem repositórios dentro — ex.: novo_mentor/ com mento_app_2/ e
 * mentor-frontend/. O Claude do espaço trabalha na raiz, com o CLAUDE.md
 * dela; o Cockpit mostra os repositórios, faz PR do escolhido e agrupa os
 * projetos cadastrados de dentro da pasta.
 *
 * Git só roda dentro de pasta que tem `.git`: `git -C` sobe pras pastas
 * acima procurando repositório e responderia por um de fora.
 */
class MonorepoService
{
    /** Pastas que nunca são repositório do espaço (dependências). */
    private const SKIP = ['node_modules', 'vendor'];

    /**
     * Frente de monorepo também é monorepo (pasta sem `.git` com um
     * worktree de cada repositório); a frente de repositório comum tem o
     * arquivo `.git` do worktree na raiz e fica de fora.
     */
    public function isMonorepo(Project $project): bool
    {
        return $project->kind !== Project::KIND_ASSISTANT
            && is_dir($project->path)
            && ! file_exists(rtrim($project->path, '/').'/.git');
    }

    /**
     * Nomes das subpastas de 1º nível com `.git` (diretório, ou arquivo
     * de worktree). Sem git: barato, serve pra listas.
     *
     * @return list<string>
     */
    public function repoNames(Project $project): array
    {
        if (! $this->isMonorepo($project)) {
            return [];
        }

        $root = rtrim($project->path, '/');
        $names = [];

        foreach (scandir($root) ?: [] as $entry) {
            if ($entry[0] === '.' || in_array($entry, self::SKIP, true)) {
                continue;
            }

            if (is_dir("{$root}/{$entry}") && file_exists("{$root}/{$entry}/.git")) {
                $names[] = $entry;
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Repositórios que podem ir pra uma frente: só os de verdade (`.git`
     * diretório). Worktree solto na raiz (`.git` arquivo) já é uma cópia.
     *
     * @return list<string>
     */
    public function sourceRepos(Project $project): array
    {
        $root = rtrim($project->path, '/');

        return array_values(array_filter($this->repoNames($project), fn (string $name) => is_dir("{$root}/{$name}/.git")));
    }

    /**
     * @return list<array{name: string, path: string, branch: ?string, changes: int, project_id: ?int}>
     */
    public function repos(Project $project): array
    {
        $root = rtrim($project->path, '/');
        $names = $this->repoNames($project);
        $registered = Project::query()->whereIn('path', array_map(fn ($n) => "{$root}/{$n}", $names))->pluck('id', 'path');

        return array_map(function (string $name) use ($root, $registered) {
            $path = "{$root}/{$name}";
            $branch = trim($this->git($path, ['branch', '--show-current']))
                ?: trim($this->git($path, ['rev-parse', '--short', 'HEAD']));
            $status = trim($this->git($path, ['status', '--porcelain']));

            return [
                'name' => $name,
                'path' => $path,
                'branch' => $branch !== '' ? $branch : null,
                'changes' => $status === '' ? 0 : count(explode("\n", $status)),
                'project_id' => $registered[$path] ?? null,
            ];
        }, $names);
    }

    /**
     * Pasta de um repositório do espaço, só se estiver na lista (nada de
     * "../" ou pasta qualquer).
     *
     * @throws InvalidArgumentException
     */
    public function repoPath(Project $project, string $name): string
    {
        if (! in_array($name, $this->repoNames($project), true)) {
            throw new InvalidArgumentException("Repositório «{$name}» não existe neste espaço.");
        }

        return rtrim($project->path, '/')."/{$name}";
    }

    /**
     * Projetos de dentro da pasta de cada monorepo: id do monorepo → ids
     * dos projetos. Cada projeto fica com o monorepo mais próximo; monorepo
     * nunca é membro de outro (fica no nível de cima).
     *
     * @param  Collection<int, Project>  $projects  projetos do nível de cima
     * @return array<int, list<int>>
     */
    public function members(Collection $projects): array
    {
        $monorepos = $projects->filter(fn (Project $p) => $this->isMonorepo($p));
        $groups = [];

        foreach ($projects as $project) {
            if ($monorepos->contains('id', $project->id)) {
                continue;
            }

            $owner = $monorepos
                ->filter(fn (Project $m) => str_starts_with(rtrim($project->path, '/').'/', rtrim($m->path, '/').'/'))
                ->sortByDesc(fn (Project $m) => strlen(rtrim($m->path, '/')))
                ->first();

            if ($owner) {
                $groups[$owner->id][] = $project->id;
            }
        }

        return $groups;
    }

    /** @param  list<string>  $args */
    private function git(string $path, array $args): string
    {
        $result = Process::path($path)->timeout(10)->run(['git', ...$args]);

        return $result->successful() ? $result->output() : '';
    }
}
