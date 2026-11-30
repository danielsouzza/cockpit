<?php

namespace App\Domain\Projects\Provisioning;

use App\Domain\Projects\Services\SafeSubprocessEnv;
use App\Models\ProjectProvision;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Um provisionamento em andamento: passos + comandos, com tudo que eles
 * imprimem indo pro `log` da linha project_provisions (a tela faz poll).
 *
 * Todo comando passa por SafeSubprocessEnv (env -i) — mesmo motivo de
 * sempre: o .env do próprio Cockpit vazaria pro `${VAR}` do compose do
 * projeto. Env extra (token do git etc.) entra como KEY=VALUE depois do
 * `env -i` e nunca aparece no log.
 */
class ProvisionRun
{
    private string $buffer = '';

    private float $lastFlush = 0;

    /** Sem provision: o log fica só em memória (API do MCP — ver output()). */
    private string $memory = '';

    public function __construct(public readonly ?ProjectProvision $provision = null) {}

    public function output(): string
    {
        $this->flush();

        return $this->memory;
    }

    public function step(string $label): void
    {
        $this->flush();
        $this->provision?->update(['step' => $label]);
        $this->write("\n▸ {$label}\n");
    }

    public function info(string $line): void
    {
        $this->write($line."\n");
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $env
     */
    public function run(
        array $command,
        ?string $cwd = null,
        int $timeout = 120,
        array $env = [],
        ?string $input = null,
        bool $allowFailure = false,
        bool $quiet = false,
    ): string {
        $this->write('$ '.implode(' ', $command)."\n");

        $pairs = array_map(fn ($k, $v) => "{$k}={$v}", array_keys($env), $env);
        $output = '';

        $result = Process::timeout($timeout)
            ->when($cwd, fn ($p) => $p->path($cwd))
            ->when($input !== null, fn ($p) => $p->input($input))
            ->run(SafeSubprocessEnv::wrap([...$pairs, ...$command]), function (string $type, string $chunk) use (&$output, $quiet) {
                // Retorno = só stdout: quem faz json_decode (compose
                // config) não pode receber os WARN que vêm no stderr.
                if ($type === 'out') {
                    $output .= $chunk;
                }

                if (! $quiet) {
                    $this->write($chunk);
                }
            });

        if (! $result->successful() && ! $allowFailure) {
            $this->flush();

            throw new RuntimeException('Comando falhou ('.$result->exitCode().'): '.implode(' ', $command)."\n".trim(substr($result->errorOutput() ?: $result->output(), -2000)));
        }

        return $output;
    }

    public function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }

        if (! $this->provision) {
            $this->memory .= $this->buffer;
            $this->buffer = '';

            return;
        }

        // Concat no SQL, não read-modify-write: o model em memória pode
        // estar velho e o log inteiro reescrito a cada linha é desperdício.
        $concat = DB::getDriverName() === 'sqlite' ? "COALESCE(log, '') || ?" : "CONCAT(COALESCE(log, ''), ?)";
        DB::update(
            "update project_provisions set log = {$concat}, updated_at = ? where id = ?",
            [$this->buffer, now(), $this->provision->id],
        );

        $this->buffer = '';
        $this->lastFlush = microtime(true);
    }

    private function write(string $text): void
    {
        // Cores/cursor do docker/npm/composer — a tela mostra texto puro.
        // Barra de progresso (\r sem \n) → fica só o último estado da linha.
        $this->buffer .= preg_replace(['/\e\[[0-9;?]*[A-Za-z]/', '/[^\n]*\r(?!\n)/'], '', $text);

        if (microtime(true) - $this->lastFlush > 0.7 || strlen($this->buffer) > 16000) {
            $this->flush();
        }
    }
}
