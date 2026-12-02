<?php

namespace App\Domain\Host;

/**
 * Manter o computador e a tela acordados. Quem segura de verdade é o
 * ajudante do host (bin/cockpit-awake, serviço de login): um container
 * não impede o host de dormir. A ligação é a pasta ~/.cockpit/awake:
 * aqui se grava o pedido (`want`) e se lê o que está valendo
 * (`status.json`, regravado pelo ajudante a cada 2 s).
 */
class KeepAwake
{
    /** Sem status.json novo nesse prazo, o ajudante está fora. */
    public const STALE_SECONDS = 10;

    public function set(bool $on): void
    {
        $dir = $this->dir();

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Atômico: o ajudante lê a qualquer momento.
        $tmp = "{$dir}/.want.".getmypid();
        file_put_contents($tmp, $on ? "on\n" : "off\n");
        rename($tmp, "{$dir}/want");
    }

    /**
     * @return array{helper: string, wanted: bool, active: bool, supported: bool, os: ?string, command: ?string}
     */
    public function status(): array
    {
        $raw = @file_get_contents($this->dir().'/status.json');
        $status = $raw === false ? [] : (json_decode($raw, true) ?? []);

        $alive = ($status['helper'] ?? null) === 'running'
            && (int) ($status['at'] ?? 0) >= time() - self::STALE_SECONDS;

        return [
            'helper' => $alive ? 'running' : 'offline',
            'wanted' => $this->wanted(),
            'active' => $alive && ($status['active'] ?? false) === true,
            'supported' => ($status['supported'] ?? false) === true,
            'os' => $status['os'] ?? null,
            'command' => $status['command'] ?? null,
        ];
    }

    private function wanted(): bool
    {
        return trim((string) @file_get_contents($this->dir().'/want')) === 'on';
    }

    private function dir(): string
    {
        return rtrim((string) config('cockpit.awake.dir'), '/');
    }
}
