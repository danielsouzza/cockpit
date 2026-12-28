<?php

use App\Models\Project;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/srv/loja']);
    Project::create(['name' => 'Loja fix', 'slug' => 'loja-fix', 'path' => '/srv/loja-fix/']);
});

/**
 * Docker de mentira: `ps` lista os containers rodando (id + pasta do
 * compose), `inspect` devolve a restart policy de cada um.
 *
 * @param  array<string, array{0: string, 1: string}>  $containers  id => [pasta, policy]
 */
function fakeDocker(array $containers, bool $down = false): void
{
    Process::fake(function (PendingProcess $process) use ($containers, $down) {
        $command = (array) $process->command;

        if ($down) {
            return Process::result(errorOutput: 'Cannot connect to the Docker daemon', exitCode: 1);
        }

        if (in_array('ps', $command, true)) {
            return Process::result(implode("\n", array_map(fn ($id, $c) => "{$id}\t{$c[0]}", array_keys($containers), $containers)));
        }

        if (in_array('inspect', $command, true)) {
            $asked = array_slice($command, array_search('inspect', $command, true) + 3);

            return Process::result(implode("\n", array_map(fn ($id) => "{$id}\t{$containers[$id][1]}", $asked)));
        }

        return Process::result();
    });
}

function updates(): array
{
    $ran = [];
    // assertRanTimes passa por todos os processos (assertRan para no primeiro).
    Process::assertRanTimes(function (PendingProcess $process) use (&$ran) {
        $command = (array) $process->command;
        if (in_array('update', $command, true)) {
            $ran[] = array_slice($command, array_search('update', $command, true) + 1);
        }

        return false;
    }, 0);

    return $ran;
}

it('põe unless-stopped nos containers de projeto que estão sem restart policy', function () {
    fakeDocker([
        'aaa' => ['/srv/loja', 'no'],
        'bbb' => ['/srv/loja', ''],
        'ccc' => ['/srv/loja-fix', 'no'],
    ]);

    $this->artisan('cockpit:keep-projects-up')->assertSuccessful();

    expect(updates())->toBe([['--restart', 'unless-stopped', 'aaa', 'bbb', 'ccc']]);
});

it('vale para compose em subpasta do projeto (workspace com vários repos)', function () {
    fakeDocker([
        'aaa' => ['/srv/loja/api', 'no'],
        'bbb' => ['/srv/loja-fix/front/', 'no'],
    ]);

    $this->artisan('cockpit:keep-projects-up')->assertSuccessful();

    expect(updates())->toBe([['--restart', 'unless-stopped', 'aaa', 'bbb']]);
});

it('não mexe em container que já volta sozinho', function () {
    fakeDocker([
        'aaa' => ['/srv/loja', 'unless-stopped'],
        'bbb' => ['/srv/loja', 'always'],
        'ccc' => ['/srv/loja', 'no'],
    ]);

    $this->artisan('cockpit:keep-projects-up')->assertSuccessful();

    expect(updates())->toBe([['--restart', 'unless-stopped', 'ccc']]);
});

it('não mexe em container de pasta que não é projeto do Cockpit', function () {
    fakeDocker([
        'aaa' => ['/srv/outro', 'no'],
        'bbb' => ['/srv/loja-velha', 'no'],
    ]);

    $this->artisan('cockpit:keep-projects-up')->assertSuccessful();

    expect(updates())->toBe([]);
    Process::assertNotRan(fn (PendingProcess $p) => in_array('inspect', (array) $p->command, true));
});

it('sem container rodando, ou com o Docker fora do ar, não faz nada e não quebra', function (bool $down) {
    fakeDocker([], $down);

    $this->artisan('cockpit:keep-projects-up')->assertSuccessful();

    expect(updates())->toBe([]);
})->with(['sem containers' => false, 'docker fora do ar' => true]);
