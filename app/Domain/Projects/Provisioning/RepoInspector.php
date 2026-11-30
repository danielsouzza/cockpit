<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Integrations\Services\GitHubClient;
use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * "Novo projeto → GitHub", antes de criar: clone raso descartável pra
 * mostrar no formulário o que o repo traz — Laravel ou não, quais
 * arquivos compose, serviços, entrada sugerida e variáveis com
 * localhost. Nada aqui fica no disco.
 */
class RepoInspector
{
    public function __construct(private GitHubClient $github) {}

    /**
     * @return array{laravel: bool, files: array<int, array<string, mixed>>, node: ?array<string, mixed>}
     */
    public function inspect(string $repository, ?string $branch): array
    {
        // /tmp do container: não depende de quem criou pasta em storage/
        // (tinker como root x web como www-data) e o `docker compose
        // config` não precisa de caminho montado no host.
        $dir = sys_get_temp_dir().'/cockpit-inspect-'.Str::random(12);

        try {
            $this->clone($repository, $branch, $dir);

            $files = [];
            foreach (ComposeStack::candidates($dir) as $file) {
                try {
                    $files[] = ['file' => $file, ...ComposeStack::describe(ComposeStack::config($dir, $file))];
                } catch (Throwable $e) {
                    $files[] = ['file' => $file, 'error' => Str::limit($e->getMessage(), 400), 'services' => [], 'web' => null, 'port' => null, 'env' => []];
                }
            }

            $laravel = LaravelStack::detect($dir);

            return ['laravel' => $laravel, 'files' => $files, 'node' => $laravel ? null : NodeStack::detect($dir)];
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function clone(string $repository, ?string $branch, string $dir): void
    {
        [$url, $env] = $this->github->cloneSpec($repository);
        $pairs = array_map(fn ($k, $v) => "{$k}={$v}", array_keys($env), $env);

        $command = array_values(array_filter(['git', 'clone', '--depth', '1', $branch ? '--branch' : null, $branch ?: null, $url, $dir]));
        $result = Process::timeout(120)->run(SafeSubprocessEnv::wrap([...$pairs, ...$command]));

        if (! $result->successful()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'git clone falhou.');
        }
    }
}
