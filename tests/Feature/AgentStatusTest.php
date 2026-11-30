<?php

use App\Domain\Projects\Presenters\SpaceTree;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    $this->dockerPs = '';
    Process::fake(fn ($process) => str_contains(json_encode($process->command), '"ps","--filter"')
        ? Process::result($this->dockerPs)
        : Process::result());
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
});

function hookEvent(array $data)
{
    return test()->withToken('secret')->postJson('/api/agent-events', ['project_path' => test()->project->path, 'session_id' => 's1', ...$data]);
}

it('guarda a atividade enquanto roda e limpa quando termina', function () {
    hookEvent(['status' => 'running', 'activity' => 'Editando App.vue'])->assertSuccessful();
    expect($this->project->latestSession()->first()->activity)->toBe('Editando App.vue');

    hookEvent(['status' => 'awaiting_review'])->assertSuccessful();
    expect($this->project->latestSession()->first())
        ->activity->toBeNull()
        ->status->toBe('awaiting_review');
});

it('abrir o espaço marca como visto: terminou vira ocioso', function () {
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW]);

    $this->get(route('projects.show', $this->project))->assertOk();

    expect($session->fresh()->status)->toBe(AgentSession::STATUS_IDLE);
});

it('não mexe em quem está rodando ou com dúvida', function () {
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_NEEDS_INPUT]);

    $this->postJson(route('projects.seen', $this->project))->assertOk();

    expect($session->fresh()->status)->toBe(AgentSession::STATUS_NEEDS_INPUT);
});

it('projeto sem container rodando aparece offline na árvore', function () {
    $this->dockerPs = $this->project->path."\n";
    $other = Project::create(['name' => 'Outro', 'slug' => 'outro', 'path' => '/tmp/outro-'.uniqid()]);

    $tree = app(SpaceTree::class)->all()->keyBy('slug');

    expect($tree['loja']['online'])->toBeTrue()
        ->and($tree['outro']['online'])->toBeFalse();
});
