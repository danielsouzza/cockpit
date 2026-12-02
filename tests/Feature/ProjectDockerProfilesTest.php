<?php

use App\Domain\Projects\Services\ProjectDockerService;
use App\Models\Project;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// "Subir" um projeto: compose com os serviços atrás de profiles (ex.: o
// front do Mentor, `dev` e `prod`) respondia "no service selected" porque
// o Cockpit só olhava o profile de um serviço chamado `app`.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/compose-'.uniqid();
    File::makeDirectory($this->dir);
    $this->project = Project::create(['name' => 'Front', 'slug' => 'front', 'path' => $this->dir]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function composeServices(array $services): void
{
    Process::fake([
        '*config*' => Process::result(json_encode(['services' => $services])),
        '*' => Process::result(''),
    ]);
}

/** Argumentos do `up` que rodou (sem o env -i do SafeSubprocessEnv). */
function upCommand(): array
{
    $up = null;
    Process::assertRan(function (PendingProcess $process) use (&$up) {
        $command = (array) $process->command;
        if (in_array('up', $command, true)) {
            $up = array_slice($command, array_search('docker', $command, true));
        }

        return $up !== null;
    });

    return $up;
}

it('todos os serviços atrás de profiles: liga o de desenvolvimento', function () {
    composeServices(['prod' => ['profiles' => ['prod']], 'dev' => ['profiles' => ['dev']]]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', '--profile', 'dev', 'up', '-d']);
});

it('sem profile de desenvolvimento conhecido: o primeiro que aparece', function () {
    composeServices(['web' => ['profiles' => ['staging']], 'worker' => ['profiles' => ['staging', 'jobs']]]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', '--profile', 'staging', 'up', '-d']);
});

it('app com profile continua mandando', function () {
    composeServices(['app' => ['profiles' => ['local']], 'dev' => ['profiles' => ['dev']]]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', '--profile', 'local', 'up', '-d']);
});

it('algum serviço sobe sem profile: não liga profile nenhum', function () {
    composeServices(['postgres' => [], 'prod' => ['profiles' => ['prod']]]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', 'up', '-d']);
});

it('COMPOSE_PROFILES no .env do projeto: o compose resolve sozinho', function () {
    File::put("{$this->dir}/.env", "COMPOSE_PROFILES=dev\n");
    composeServices(['dev' => ['profiles' => ['dev']]]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', 'up', '-d']);
    Process::assertNotRan(fn (PendingProcess $p) => in_array('config', (array) $p->command, true));
});

it('compose sem serviço nenhum: sobe sem profile, sem quebrar', function () {
    composeServices([]);

    app(ProjectDockerService::class)->start($this->project);

    expect(upCommand())->toBe(['docker', 'compose', 'up', '-d']);
});
