<?php

use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->project = Project::create(['name' => 'App', 'slug' => 'app', 'path' => '/tmp/cockpit-docker-state']);
});

it('confirma o estado real depois de cada clique', function () {
    $state = 'exited';
    Process::fake(function ($process) use (&$state) {
        $command = (array) $process->command;
        if (in_array('up', $command, true)) {
            $state = 'running';
        } elseif (in_array('stop', $command, true)) {
            $state = 'exited';
        }

        return Process::result(in_array('ps', $command, true)
            ? json_encode(['Service' => 'web', 'State' => $state])
            : '');
    });

    $this->getJson(route('projects.docker.status', $this->project))->assertOk()->assertJsonPath('running', false);
    $this->postJson(route('projects.docker.start', $this->project))->assertOk()->assertJsonPath('running', true);
    $this->postJson(route('projects.docker.stop', $this->project))->assertOk()->assertJsonPath('running', false);
});

it('distingue o app parado de um serviço auxiliar ativo', function () {
    Process::fake(['*' => Process::result(json_encode([
        ['Service' => 'web', 'State' => 'exited', 'Labels' => 'traefik.enable=true,traefik.http.routers.app.rule=Host(`app.localhost`)'],
        ['Service' => 'database-admin', 'State' => 'running', 'Labels' => 'traefik.enable=true,traefik.http.routers.db.rule=Host(`db.app.localhost`)'],
    ]))]);

    $this->getJson(route('projects.docker.status', $this->project))->assertOk()->assertJsonPath('running', false);
    $this->postJson(route('projects.docker.start', $this->project))->assertUnprocessable()->assertJsonPath('running', false);
});

it('expõe erros do Docker em vez de reportar que parou', function () {
    Process::fake(['*' => Process::result(errorOutput: 'Docker indisponível.', exitCode: 1)]);

    $this->getJson(route('projects.docker.status', $this->project))->assertStatus(503)->assertJsonPath('message', 'Docker indisponível.');
    $this->postJson(route('projects.docker.stop', $this->project))->assertUnprocessable()->assertJsonStructure(['message']);
});

it('consulta se o preview responde sem confundir isso com container ativo', function () {
    Process::fake(['*' => Process::result('{"Service":"web","State":"running"}')]);
    Http::fake(['http://traefik' => Http::sequence()->push('', 503)->push('', 302)]);

    $uri = route('projects.docker.status', ['project' => $this->project, 'preview' => 1]);
    $this->getJson($uri)->assertOk()->assertJsonPath('running', true)->assertJsonPath('preview_ready', false);
    $this->getJson($uri)->assertOk()->assertJsonPath('preview_ready', true);
});

it('recupera a rede recriando apenas o serviço parado afetado e repete o up uma vez', function () {
    $network = str_repeat('a', 64);
    $container = str_repeat('b', 64);
    $upCalls = 0;
    Process::fake(function ($process) use ($network, $container, &$upCalls) {
        $command = (array) $process->command;

        return match (true) {
            in_array('--force-recreate', $command, true) => Process::result(),
            in_array('up', $command, true) => ++$upCalls === 1
                ? Process::result(errorOutput: "failed to set up container networking: network {$network} not found", exitCode: 1)
                : Process::result(),
            in_array('ps', $command, true) => Process::result(json_encode([
                ['ID' => substr($container, 0, 12), 'Service' => 'web', 'State' => $upCalls === 1 ? 'exited' : 'running'],
                ['ID' => str_repeat('c', 12), 'Service' => 'database', 'State' => 'running'],
            ])),
            in_array('inspect', $command, true) => Process::result(json_encode([
                'id' => $container, 'state' => 'exited', 'path' => $this->project->path,
                'networks' => ['default' => ['NetworkID' => $network]],
            ])),
            default => Process::result(),
        };
    });

    $this->postJson(route('projects.docker.start', $this->project))->assertOk()->assertJsonPath('running', true);
    expect($upCalls)->toBe(2);
    Process::assertRan(function ($process) {
        $command = (array) $process->command;

        return array_slice($command, -5) === ['up', '--no-start', '--no-deps', '--force-recreate', 'web'];
    });
});

it('preserva um serviço com réplica ativa quando outra perdeu a rede', function () {
    $network = str_repeat('a', 64);
    Process::fake([
        "*'up'*" => Process::result(errorOutput: "failed to set up container networking: network {$network} not found", exitCode: 1),
        "*'ps'*" => Process::result(json_encode([
            ['ID' => str_repeat('b', 12), 'Service' => 'web', 'State' => 'exited'],
            ['ID' => str_repeat('c', 12), 'Service' => 'web', 'State' => 'running'],
        ])),
        '*' => Process::result(),
    ]);

    $this->postJson(route('projects.docker.start', $this->project))->assertUnprocessable();
    Process::assertNotRan(fn ($process) => in_array('--force-recreate', (array) $process->command, true));
});
