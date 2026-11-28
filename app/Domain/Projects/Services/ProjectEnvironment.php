<?php

namespace App\Domain\Projects\Services;

use App\Models\Project;
use RuntimeException;

/**
 * Arquivos .env de um projeto, lidos e gravados como texto puro.
 */
class ProjectEnvironment
{
    private const SKIP_DIRS = ['node_modules', 'vendor', '.git', 'storage', 'bootstrap'];

    /**
     * .env e .env.* (sem .example/.sample) na raiz e um nível abaixo —
     * compose com backend/.env, frontend/.env etc.
     *
     * @return array<int, string> caminhos relativos ao projeto
     */
    public function files(Project $project): array
    {
        $root = rtrim($project->path, '/');
        $dirs = [''];

        foreach (glob("{$root}/*", GLOB_ONLYDIR) ?: [] as $dir) {
            if (! in_array(basename($dir), self::SKIP_DIRS, true)) {
                $dirs[] = basename($dir).'/';
            }
        }

        $files = [];
        foreach ($dirs as $dir) {
            foreach ([...glob("{$root}/{$dir}.env") ?: [], ...glob("{$root}/{$dir}.env.*") ?: []] as $file) {
                if (is_file($file) && ! preg_match('/\.(example|sample|dist|template)$/', $file)) {
                    $files[] = $dir.basename($file);
                }
            }
        }

        return $files;
    }

    public function read(Project $project, string $file): string
    {
        return str_replace("\r\n", "\n", (string) @file_get_contents($this->resolve($project, $file)));
    }

    public function write(Project $project, string $file, string $content): void
    {
        $content = str_replace("\r\n", "\n", $content);
        file_put_contents($this->resolve($project, $file), $content === '' ? '' : rtrim($content, "\n")."\n");
    }

    /**
     * Caminho absoluto, só se for um dos .env listados (nada de ../).
     */
    public function resolve(Project $project, string $file): string
    {
        // .env da raiz sempre vale (cria se não existir).
        if ($file !== '.env' && ! in_array($file, $this->files($project), true)) {
            throw new RuntimeException("{$file} não é um arquivo .env deste projeto.");
        }

        return rtrim($project->path, '/').'/'.$file;
    }
}
