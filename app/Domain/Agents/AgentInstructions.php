<?php

namespace App\Domain\Agents;

use App\Models\Project;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * O que os agentes leem antes de começar: o CLAUDE.md global (~/.claude,
 * o mesmo do Claude do host — só o agent-runner monta essa pasta) e os
 * CLAUDE.md das pastas do projeto. O Claude Code carrega o CLAUDE.md da
 * pasta de trabalho e de todas as pastas acima dela; dentro dos
 * containers só a pasta de projetos existe, então a cadeia para nela.
 */
class AgentInstructions
{
    public const MAX_BYTES = 200 * 1024;

    /** Por pasta, nesta ordem (CLAUDE.local.md = pessoal, fora do git). */
    private const PER_DIR = ['CLAUDE.md', 'CLAUDE.local.md'];

    /**
     * @return array{path: string, content: string, skills: array<int, string>}
     *
     * @throws RuntimeException agent-runner fora do ar
     */
    public function global(): array
    {
        try {
            return $this->runner()->get('/instructions')->throw()->json();
        } catch (Throwable $e) {
            throw new RuntimeException('Não consegui falar com o agent-runner: '.$e->getMessage(), previous: $e);
        }
    }

    /** @return array{path: string, content: string, skills: array<int, string>} */
    public function saveGlobal(string $content): array
    {
        try {
            return $this->runner()->put('/instructions', ['content' => $content])->throw()->json();
        } catch (Throwable $e) {
            throw new RuntimeException('Não consegui salvar pelo agent-runner: '.$e->getMessage(), previous: $e);
        }
    }

    /**
     * Arquivos que o agente do espaço lê, na ordem em que entram (global
     * primeiro, pasta do projeto por último), e as skills que ele enxerga.
     *
     * @return array{files: array<int, array{scope: string, path: string, content: string}>, skills: array{project: array<int, string>, global: array<int, string>}, global_error: ?string}
     */
    public function chain(Project $project): array
    {
        $files = [];
        $globalSkills = [];
        $globalError = null;

        try {
            $global = $this->global();
            $files[] = ['scope' => 'global', 'path' => $global['path'], 'content' => $global['content']];
            $globalSkills = $global['skills'] ?? [];
        } catch (RuntimeException $e) {
            $globalError = $e->getMessage();
        }

        $root = realpath((string) config('cockpit.projects_dir'));
        $path = realpath($project->path);
        $inside = $root !== false && $path !== false && ($path === $root || str_starts_with($path, $root.'/'));

        if ($inside) {
            // Da pasta de projetos até a do projeto (de cima pra baixo).
            $dir = $root;
            $dirs = [$root];
            foreach (array_filter(explode('/', substr($path, strlen($root)))) as $segment) {
                $dir .= '/'.$segment;
                $dirs[] = $dir;
            }

            foreach ($dirs as $d) {
                foreach (self::PER_DIR as $name) {
                    if (is_file("{$d}/{$name}")) {
                        $files[] = ['scope' => $d === $path ? 'project' : 'parent', 'path' => "{$d}/{$name}", 'content' => (string) file_get_contents("{$d}/{$name}")];
                    }
                }
            }

            if (is_file("{$path}/.claude/CLAUDE.md")) {
                $files[] = ['scope' => 'project', 'path' => "{$path}/.claude/CLAUDE.md", 'content' => (string) file_get_contents("{$path}/.claude/CLAUDE.md")];
            }
        }

        return [
            'files' => $files,
            'skills' => ['project' => $inside ? $this->skillsIn("{$path}/.claude/skills") : [], 'global' => $globalSkills],
            'global_error' => $globalError,
        ];
    }

    /** @return array<int, string> */
    private function skillsIn(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $names = array_values(array_filter(scandir($dir) ?: [], fn ($n) => $n[0] !== '.' && is_dir("{$dir}/{$n}")));
        sort($names);

        return $names;
    }

    private function runner(): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))
            ->baseUrl(config('cockpit.agent_runner_url'))
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout(10);
    }
}
