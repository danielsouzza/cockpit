<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use Illuminate\Support\Facades\Process;

/**
 * Arquivos que o Cockpit escreve no projeto sem mexer no que é versionado:
 * .env (chave a chave) e ignores locais. Usado pelos dois stacks.
 */
class LocalFiles
{
    /** Gerados pelo Cockpit em todo projeto — nunca vão pro git. */
    public const IGNORES = ['docker-compose.override.yml', '.claude/settings.json', '.claude/settings.local.json'];

    /**
     * KEY=value: substitui a linha (descomentando `# KEY=` dos starter
     * kits, que vêm com DB_HOST etc. comentados) ou acrescenta no fim.
     */
    public static function setEnv(string $env, string $key, string $value): string
    {
        $line = addcslashes("{$key}={$value}", '\\$');
        $key = preg_quote($key, '/');

        foreach (["/^{$key}=.*$/m", "/^[ \\t]*#?[ \\t]*{$key}=.*$/m"] as $pattern) {
            if (preg_match($pattern, $env)) {
                return preg_replace($pattern, $line, $env, 1);
            }
        }

        return rtrim($env, "\n")."\n{$key}={$value}\n";
    }

    /**
     * Aplica $vars no .env do projeto (cria se não existir).
     *
     * @param  array<string, string>  $vars
     */
    public static function writeEnv(string $path, array $vars): void
    {
        $file = "{$path}/.env";
        $env = is_file($file) ? (string) file_get_contents($file) : '';

        foreach ($vars as $key => $value) {
            $env = self::setEnv($env, $key, $value);
        }

        file_put_contents($file, ltrim(rtrim($env, "\n")."\n", "\n"));
    }

    /** Arquivo versionado no git do projeto (Cockpit nunca escreve nele). */
    public static function tracked(string $path, string $file): bool
    {
        return is_dir("{$path}/.git") && Process::path($path)
            ->run(SafeSubprocessEnv::wrap(['git', 'ls-files', '--error-unmatch', '--', $file]))
            ->successful();
    }

    /**
     * Ignore que não sai da máquina: .git/info/exclude em repo clonado
     * (não mexe no .gitignore versionado deles); .gitignore em projeto
     * novo, que ainda nem tem .git e é nosso.
     *
     * @param  array<int, string>  $entries
     */
    public static function exclude(string $path, array $entries): void
    {
        $file = is_dir("{$path}/.git") ? "{$path}/.git/info/exclude" : "{$path}/.gitignore";
        @mkdir(dirname($file), 0755, true);
        $content = is_file($file) ? (string) file_get_contents($file) : '';

        foreach ($entries as $entry) {
            if (! preg_match('/^\/?'.preg_quote(ltrim($entry, '/'), '/').'$/m', $content)) {
                $content = rtrim($content, "\n")."\n/".ltrim($entry, '/')."\n";
            }
        }

        file_put_contents($file, ltrim($content, "\n"));
    }
}
