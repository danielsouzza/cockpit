<?php

use App\Domain\Host\KeepAwake;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

// Manter o computador acordado: o Laravel (no container) só grava o
// pedido em ~/.cockpit/awake/want e lê o status.json que o ajudante do
// host (bin/cockpit-awake) escreve. O ajudante é testado de verdade, com
// `sleep` no lugar do caffeinate.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-awake-'.uniqid();
    config(['cockpit.awake.dir' => $this->dir, 'cockpit.hook_token' => 'secret']);
});

afterEach(function () {
    if (isset($this->helper)) {
        $this->helper->signal(SIGTERM);
        $this->helper->wait();
    }
    File::deleteDirectory($this->dir);
});

function awakeStatus(string $dir): array
{
    return json_decode((string) @file_get_contents("{$dir}/status.json"), true) ?? [];
}

/** Espera o status.json satisfazer $check (o ajudante roda num laço). */
function waitAwake(string $dir, Closure $check, float $seconds = 6): array
{
    $until = microtime(true) + $seconds;
    do {
        $status = awakeStatus($dir);
        if ($check($status)) {
            return $status;
        }
        usleep(50_000);
    } while (microtime(true) < $until);

    throw new RuntimeException('status.json não chegou no estado esperado: '.json_encode($status));
}

function startHelper(string $dir, array $env = []): Process
{
    File::ensureDirectoryExists($dir);
    $process = new Process([base_path('bin/cockpit-awake')], null, [
        'COCKPIT_AWAKE_DIR' => $dir,
        'COCKPIT_AWAKE_COMMAND' => 'sleep 300',
        'COCKPIT_AWAKE_INTERVAL' => '0.1',
        'COCKPIT_GITHUB_SYNC_DIR' => "{$dir}/sync",
        ...$env,
    ]);
    $process->start();

    return $process;
}

function alive(?int $pid): bool
{
    return $pid > 1 && posix_kill($pid, 0);
}

describe('ajudante do host (bin/cockpit-awake)', function () {
    it('sem pedido: fica desligado, e o status diz que está vivo', function () {
        $this->helper = startHelper($this->dir);

        $status = waitAwake($this->dir, fn ($s) => ($s['helper'] ?? null) === 'running');

        expect($status['active'])->toBeFalse()
            ->and($status['command'])->toBe('sleep 300')
            ->and($status['at'])->toBeGreaterThanOrEqual(time() - 2);
    });

    it('pedido on: sobe o comando uma vez; off: derruba', function () {
        $this->helper = startHelper($this->dir);
        File::put("{$this->dir}/want", "on\n");

        $on = waitAwake($this->dir, fn ($s) => ($s['active'] ?? false) === true);
        expect(alive($on['pid']))->toBeTrue();

        usleep(400_000); // várias voltas do laço: continua o mesmo processo
        expect(awakeStatus($this->dir)['pid'])->toBe($on['pid']);

        File::put("{$this->dir}/want", 'off');
        waitAwake($this->dir, fn ($s) => ($s['active'] ?? true) === false);
        usleep(100_000);
        expect(alive($on['pid']))->toBeFalse();
    });

    it('o comando morreu sozinho com o pedido on: sobe de novo', function () {
        $this->helper = startHelper($this->dir);
        File::put("{$this->dir}/want", 'on');
        $first = waitAwake($this->dir, fn ($s) => ($s['active'] ?? false) === true);

        // pid de verdade antes de matar: posix_kill(0) mataria o grupo inteiro (o próprio teste)
        expect($first['pid'])->toBeInt()->toBeGreaterThan(1);
        posix_kill($first['pid'], SIGKILL);

        $again = waitAwake($this->dir, fn ($s) => ($s['active'] ?? false) === true && $s['pid'] !== $first['pid']);
        expect(alive($again['pid']))->toBeTrue();
    });

    it('ajudante encerrado: derruba o comando e avisa no status', function () {
        $this->helper = startHelper($this->dir);
        File::put("{$this->dir}/want", 'on');
        $on = waitAwake($this->dir, fn ($s) => ($s['active'] ?? false) === true);

        $this->helper->signal(SIGTERM);
        $this->helper->wait();
        unset($this->helper);

        usleep(100_000);
        expect(alive($on['pid']))->toBeFalse()
            ->and(awakeStatus($this->dir)['helper'])->toBe('stopped')
            ->and(awakeStatus($this->dir)['active'])->toBeFalse();
    });
});

describe('ajudante do host: contas do gh (Sincronizar)', function () {
    // `gh` falso: anota os argumentos e responde como o `gh auth status --json hosts --show-token`.
    function fakeGh(string $dir, string $body): string
    {
        File::ensureDirectoryExists($dir);
        File::put("{$dir}/gh", "#!/usr/bin/env bash\necho \"\$*\" >> {$dir}/gh-calls\n{$body}\n");
        chmod("{$dir}/gh", 0755);

        return "{$dir}/gh";
    }

    function waitFile(string $path, float $seconds = 6): string
    {
        $until = microtime(true) + $seconds;
        while (! file_exists($path) && microtime(true) < $until) {
            usleep(50_000);
        }

        return (string) @file_get_contents($path);
    }

    it('com pedido: grava a saída do gh só pro dono, depois o status, e apaga o pedido', function () {
        $json = '{"hosts":{"github.com":[{"login":"eu","token":"tok-eu","active":true}]}}';
        $gh = fakeGh($this->dir, "echo '{$json}'");
        File::ensureDirectoryExists("{$this->dir}/sync");
        File::put("{$this->dir}/sync/request", '');
        $this->helper = startHelper($this->dir, ['COCKPIT_GH_COMMAND' => $gh]);

        expect(trim(waitFile("{$this->dir}/sync/status")))->toBe('ok')
            ->and(trim(File::get("{$this->dir}/sync/accounts.json")))->toBe($json)
            ->and(fileperms("{$this->dir}/sync/accounts.json") & 0777)->toBe(0600)
            ->and(file_exists("{$this->dir}/sync/request"))->toBeFalse()
            ->and(trim(File::get("{$this->dir}/gh-calls")))->toBe('auth status --json hosts --show-token');
    });

    it('sem pedido: não chama o gh', function () {
        $gh = fakeGh($this->dir, 'echo {}');
        File::ensureDirectoryExists("{$this->dir}/sync");
        $this->helper = startHelper($this->dir, ['COCKPIT_GH_COMMAND' => $gh]);

        waitAwake($this->dir, fn ($s) => ($s['helper'] ?? null) === 'running');
        usleep(300_000);
        expect(file_exists("{$this->dir}/gh-calls"))->toBeFalse()
            ->and(file_exists("{$this->dir}/sync/accounts.json"))->toBeFalse();
    });

    it('gh falhou: status com o erro, sem accounts.json', function () {
        $gh = fakeGh($this->dir, 'echo "not logged in" >&2; exit 1');
        File::ensureDirectoryExists("{$this->dir}/sync");
        File::put("{$this->dir}/sync/request", '');
        $this->helper = startHelper($this->dir, ['COCKPIT_GH_COMMAND' => $gh]);

        expect(trim(waitFile("{$this->dir}/sync/status")))->toBe('erro: not logged in')
            ->and(file_exists("{$this->dir}/sync/accounts.json"))->toBeFalse()
            ->and(file_exists("{$this->dir}/sync/request"))->toBeFalse();
    });
});

describe('KeepAwake (lado do Cockpit)', function () {
    it('grava o pedido', function () {
        app(KeepAwake::class)->set(true);
        expect(trim(File::get("{$this->dir}/want")))->toBe('on');

        app(KeepAwake::class)->set(false);
        expect(trim(File::get("{$this->dir}/want")))->toBe('off');
    });

    it('ajudante vivo: status dele, com o pedido', function () {
        File::ensureDirectoryExists($this->dir);
        File::put("{$this->dir}/want", 'on');
        File::put("{$this->dir}/status.json", json_encode(['helper' => 'running', 'os' => 'macos', 'command' => 'caffeinate -dims', 'supported' => true, 'active' => true, 'pid' => 1, 'at' => time()]));

        expect(app(KeepAwake::class)->status())->toBe([
            'helper' => 'running', 'wanted' => true, 'active' => true, 'supported' => true, 'os' => 'macos', 'command' => 'caffeinate -dims',
        ]);
    });

    it('status velho (ajudante parou sem avisar) ou ausente: offline, nada ativo', function () {
        File::ensureDirectoryExists($this->dir);
        File::put("{$this->dir}/status.json", json_encode(['helper' => 'running', 'active' => true, 'supported' => true, 'os' => 'macos', 'command' => 'caffeinate -dims', 'at' => time() - 11]));
        expect(app(KeepAwake::class)->status())->toMatchArray(['helper' => 'offline', 'active' => false, 'wanted' => false]);

        File::put("{$this->dir}/status.json", json_encode(['helper' => 'running', 'active' => true, 'at' => time() - 9]));
        expect(app(KeepAwake::class)->status())->toMatchArray(['helper' => 'running', 'active' => true]);

        File::delete("{$this->dir}/status.json");
        expect(app(KeepAwake::class)->status())->toMatchArray(['helper' => 'offline', 'active' => false]);
    });

    it('sistema sem comando (Linux sem systemd-inhibit): diz que não tem suporte', function () {
        File::ensureDirectoryExists($this->dir);
        File::put("{$this->dir}/status.json", json_encode(['helper' => 'running', 'os' => 'linux', 'command' => '', 'supported' => false, 'active' => false, 'at' => time()]));

        expect(app(KeepAwake::class)->status())->toMatchArray(['helper' => 'running', 'supported' => false, 'os' => 'linux']);
    });

    it('ajudante que avisou que parou: offline', function () {
        File::ensureDirectoryExists($this->dir);
        File::put("{$this->dir}/status.json", json_encode(['helper' => 'stopped', 'active' => false, 'at' => time()]));

        expect(app(KeepAwake::class)->status()['helper'])->toBe('offline');
    });
});

describe('rotas', function () {
    it('o assistente (MCP) liga com o token e recebe o status', function () {
        $this->postJson('/api/assistant/keep-awake', ['on' => true])->assertUnauthorized();

        $this->withToken('secret')->postJson('/api/assistant/keep-awake', ['on' => true])
            ->assertOk()->assertJson(['wanted' => true, 'helper' => 'offline']);
        expect(trim(File::get("{$this->dir}/want")))->toBe('on');
    });

    it('Configurações: status e interruptor', function () {
        $this->getJson('/settings/keep-awake')->assertOk()->assertJson(['helper' => 'offline', 'wanted' => false]);

        $this->postJson('/settings/keep-awake', ['on' => false])->assertOk()->assertJson(['wanted' => false]);
        expect(trim(File::get("{$this->dir}/want")))->toBe('off');
    });

    it('on precisa ser true ou false, sem gravar nada', function () {
        $this->postJson('/settings/keep-awake', ['on' => 'sim'])->assertUnprocessable();
        $this->withToken('secret')->postJson('/api/assistant/keep-awake', [])->assertUnprocessable();

        expect(File::exists("{$this->dir}/want"))->toBeFalse();
    });
});
