<?php

use App\Models\Project;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    // Compose novo: um JSON por linha.
    Process::fake(function ($process) {
        $command = implode(' ', (array) $process->command);

        return match (true) {
            str_contains($command, 'compose ps -a --format json') => Process::result(
                '{"Service":"frontend","Name":"crm-frontend-1","State":"running","Status":"Up 5 minutes"}'."\n".
                '{"Service":"backend","Name":"crm-backend-1","State":"exited","Status":"Exited (1) 2 minutes ago"}'
            ),
            str_contains($command, 'compose logs') && str_ends_with($command, 'outro') => Process::result('', 'no such service: outro', 1),
            str_contains($command, 'compose logs') => Process::result("linha 1\nError: boom\n"),
            default => Process::result(''),
        };
    });

    $this->project = Project::create(['name' => 'crm', 'slug' => 'crm', 'path' => '/tmp/crm']);
});

it('lista os containers do compose', function () {
    $this->getJson(route('projects.docker.containers', $this->project))
        ->assertOk()
        ->assertJsonPath('containers.0.service', 'backend')
        ->assertJsonPath('containers.0.state', 'exited')
        ->assertJsonPath('containers.1.service', 'frontend');
});

it('devolve o log do serviço escolhido', function () {
    $this->getJson(route('projects.docker.logs', [$this->project, 'service' => 'backend', 'tail' => 200]))
        ->assertOk()
        ->assertJsonPath('log', "linha 1\nError: boom\n");

    Process::assertRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'logs --no-color --no-log-prefix --tail 200 backend'));
});

it('recusa serviço que não é do projeto', function () {
    $this->getJson(route('projects.docker.logs', [$this->project, 'service' => 'outro']))
        ->assertStatus(422);
});
