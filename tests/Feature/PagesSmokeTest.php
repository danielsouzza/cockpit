<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Project;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Process::fake();
});

it('renderiza o dashboard com a árvore compartilhada', function () {
    Project::create(['name' => 'crm', 'slug' => 'crm', 'path' => '/tmp/crm']);

    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->has('candidates')
        ->missing('projects')
        ->has('spaces', 1));
});

it('renderiza o espaço e só roda o que o reload parcial pede', function () {
    $project = Project::create(['name' => 'crm', 'slug' => 'crm', 'path' => '/tmp/crm']);

    $this->get(route('projects.show', $project))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Projects/Terminal')->has('baseBranches')->has('dockerRunning'));

    $ran = [];
    Process::fake(function ($process) use (&$ran) {
        $ran[] = implode(' ', (array) $process->command);

        return Process::result('');
    });

    $this->get(route('projects.show', $project), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'Projects/Terminal',
        'X-Inertia-Partial-Data' => 'workBoards',
    ])->assertOk();

    expect($ran)->toBe([]);
});
