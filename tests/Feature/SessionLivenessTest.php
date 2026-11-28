<?php

use App\Domain\Agents\Services\SessionLiveness;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    $this->project = Project::create(['name' => 'River', 'slug' => 'river', 'path' => '/tmp/river']);
    $this->session = fn (string $status, ?string $transcript = '/log') => AgentSession::create([
        'project_id' => $this->project->id,
        'status' => $status,
        'transcript_path' => $transcript,
    ]);
});

it('marca ocioso o que não tem processo vivo no agent-runner', function () {
    $dead = ($this->session)('running');
    $live = ($this->session)('needs_input');
    $external = ($this->session)('running', null);
    Http::fake(['runner/sessions' => Http::response(['live' => [(string) $live->id]])]);

    app(SessionLiveness::class)->reconcile();

    expect($dead->fresh()->status)->toBe('idle')
        ->and($live->fresh()->status)->toBe('needs_input')
        ->and($external->fresh()->status)->toBe('running');
});

it('runner fora do ar = nada rodando', function () {
    $session = ($this->session)('awaiting_review');
    Http::fake(fn () => throw new ConnectionException('refused'));

    app(SessionLiveness::class)->reconcile();

    expect($session->fresh()->status)->toBe('idle');
});

it('resposta inesperada do runner não mexe em nada', function () {
    $session = ($this->session)('running');
    Http::fake(['runner/sessions' => Http::response('', 404)]);

    app(SessionLiveness::class)->reconcile();

    expect($session->fresh()->status)->toBe('running');
});

it('agent-runner avisa saída do processo', function () {
    $session = ($this->session)('running');

    $this->withToken('secret')
        ->postJson("/api/agent-sessions/{$session->id}/exited")
        ->assertOk()
        ->assertJson(['status' => 'idle']);

    expect($session->fresh()->status)->toBe('idle');
});
