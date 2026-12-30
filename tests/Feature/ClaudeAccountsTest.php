<?php

use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->live = [];
    Http::fake(fn ($request) => match (true) {
        str_ends_with($request->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_contains($request->url(), '/accounts/') && $request->method() === 'GET' => Http::response(['logged_in' => true, 'email' => 'eu@x.com', 'organization' => null]),
        default => Http::response(['status' => 'spawned', 'ok' => true]),
    });
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
});

it('cria a conta atual como principal no primeiro uso', function () {
    expect(ClaudeAccount::primary())->slug->toBe('default')->is_primary->toBeTrue()
        ->and($this->project->claudeAccount()->slug)->toBe('default');
});

it('adiciona conta com slug próprio e abre o login no agent-runner', function () {
    $this->postJson(route('claude-accounts.store'), ['name' => 'Empresa'])
        ->assertOk()
        ->assertJsonPath('ws_url', fn ($url) => str_contains($url, '/ws/sessions/login-empresa'));

    Http::assertSent(fn ($r) => $r->url() === 'http://runner/accounts/empresa/login');
});

it('spawn manda a conta do projeto e grava na sessão', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $this->project->update(['claude_account_id' => $empresa->id]);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    $this->post(route('sessions.start', $this->project))->assertRedirect();

    // account_name: o chat diz qual conta saiu do login.
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['account'] === 'empresa' && $r['account_name'] === 'Empresa' && $r['restart'] === false);
    expect($session->fresh()->claude_account_id)->toBe($empresa->id);
});

it('instância sem conta herda a do projeto principal', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $this->project->update(['claude_account_id' => $empresa->id]);
    $instance = Project::create(['name' => 'Loja — x', 'slug' => 'loja-x', 'path' => '/tmp/lx-'.uniqid(), 'parent_project_id' => $this->project->id, 'is_worktree' => true]);

    expect($instance->claudeAccount()->id)->toBe($empresa->id);
});

it('trocar conta com terminal ocioso sobe de novo com resume, sem mexer nos outros', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_account_id' => ClaudeAccount::primary()->id]);
    $this->live = [(string) $session->id, '999'];

    $this->putJson(route('projects.claude-account', $this->project), ['account_id' => $empresa->id])
        ->assertOk()->assertJsonPath('result', 'switched');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$session->id}/spawn") && $r['restart'] === true && $r['account'] === 'empresa' && $r['initial_prompt'] === null);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sessions/999/'));
});

it('respondendo: pede confirmação; com force troca e manda continuar', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING, 'claude_account_id' => ClaudeAccount::primary()->id]);
    $this->live = [(string) $session->id];

    $this->putJson(route('projects.claude-account', $this->project), ['account_id' => $empresa->id])
        ->assertStatus(409)->assertJsonPath('result', 'busy');
    expect($this->project->fresh()->claude_account_id)->toBeNull();

    $this->putJson(route('projects.claude-account', $this->project), ['account_id' => $empresa->id, 'force' => true])
        ->assertOk()->assertJsonPath('result', 'switched');
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/spawn') && $r['restart'] === true && $r['initial_prompt'] === 'continue');
});

it('sem terminal aberto só grava a escolha', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);

    $this->putJson(route('projects.claude-account', $this->project), ['account_id' => $empresa->id])->assertJsonPath('result', 'saved');
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('não remove a principal nem a conta atual; remover devolve projetos pra principal', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $default = ClaudeAccount::primary();
    $this->project->update(['claude_account_id' => $empresa->id]);

    $this->deleteJson(route('claude-accounts.destroy', $default))->assertStatus(422);
    $this->deleteJson(route('claude-accounts.destroy', $empresa))->assertOk();

    expect($this->project->fresh()->claude_account_id)->toBeNull();
    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && $r->url() === 'http://runner/accounts/empresa');
});

it('tornar principal troca a principal', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    ClaudeAccount::primary();

    $this->postJson(route('claude-accounts.primary', $empresa))->assertOk();

    expect(ClaudeAccount::primary()->id)->toBe($empresa->id)
        ->and(ClaudeAccount::where('is_primary', true)->count())->toBe(1);
});

it('compartilha as contas pra barra do topo, a principal primeiro, sem chamar o agent-runner', function () {
    $primary = ClaudeAccount::primary();
    ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa', 'limited_until' => now()->addHour()]);
    ClaudeAccount::create(['slug' => 'antiga', 'name' => 'Antiga', 'limited_until' => now()->subHour()]);

    $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
        ->has('claudeAccountsNav', 3)
        ->where('claudeAccountsNav.0.id', $primary->id)
        ->where('claudeAccountsNav.0.is_primary', true)
        ->where('claudeAccountsNav.0.limited_until', null)
        ->where('claudeAccountsNav.1.name', 'Antiga')
        ->where('claudeAccountsNav.1.limited_until', null)
        ->where('claudeAccountsNav.2.name', 'Empresa')
        ->where('claudeAccountsNav.2.limited_until', fn ($v) => $v !== null));

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/accounts/'));
});

it('lista de contas diz quantos espaços usam cada uma', function () {
    $empresa = ClaudeAccount::create(['slug' => 'empresa', 'name' => 'Empresa']);
    $this->project->update(['claude_account_id' => $empresa->id]);

    $accounts = collect($this->getJson(route('claude-accounts.index'))->assertOk()->json('accounts'))->keyBy('slug');

    expect($accounts['empresa']['projects_count'])->toBe(1)
        ->and($accounts['default']['projects_count'])->toBe(0);
});
