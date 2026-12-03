<?php

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Accounts\UsageLimit;
use App\Jobs\HandleUsageLimit;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

const LIMIT_MSG = "You've hit your 5-hour limit · resets 5:30pm (UTC)";

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->loggedIn = ['default' => true, 'pessoal' => true, 'reserva' => false];
    Http::fake(fn ($request) => preg_match('~/accounts/([a-z0-9-]+)$~', $request->url(), $m) && $request->method() === 'GET'
        ? Http::response(['logged_in' => $this->loggedIn[$m[1]] ?? false])
        : Http::response(['status' => 'spawned']));

    $this->primary = ClaudeAccount::primary();
    $this->pessoal = ClaudeAccount::create(['slug' => 'pessoal', 'name' => 'Pessoal']);
    ClaudeAccount::create(['slug' => 'reserva', 'name' => 'Reserva']);
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_account_id' => $this->primary->id]);
});

function reportLimit()
{
    return test()->withToken('secret')->postJson('/api/agent-sessions/'.test()->session->id.'/limit', ['message' => LIMIT_MSG]);
}

it('lê o horário de reset do aviso', function () {
    $now = CarbonImmutable::parse('2026-12-01 14:00', 'UTC');

    expect(UsageLimit::resetsAt(LIMIT_MSG, $now)->format('Y-m-d H:i'))->toBe('2026-12-01 17:30')
        ->and(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 2:30pm (America/Sao_Paulo)", $now)->format('H:i'))->toBe('17:30')
        ->and(UsageLimit::resetsAt('limite esquisito', $now)->format('H:i'))->toBe('19:00');

    $late = CarbonImmutable::parse('2026-12-01 18:00', 'UTC');
    expect(UsageLimit::resetsAt(LIMIT_MSG, $late)->format('Y-m-d H:i'))->toBe('2026-12-02 17:30');
});

it('com troca automática: marca a conta e passa o projeto pra próxima livre logada', function () {
    Setting::put('claude.auto_switch', true);

    reportLimit()->assertOk();

    expect($this->primary->fresh()->isLimited())->toBeTrue()
        ->and($this->project->fresh()->claude_account_id)->toBe($this->pessoal->id);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/spawn")
        && $r['restart'] === true && $r['account'] === 'pessoal' && $r['initial_prompt'] === 'continue');
});

it('desligada: só marca a conta, não troca', function () {
    reportLimit()->assertOk();

    expect($this->primary->fresh()->isLimited())->toBeTrue()
        ->and($this->project->fresh()->claude_account_id)->toBeNull();
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('pula conta no limite e conta sem login; sem nenhuma livre não troca', function () {
    Setting::put('claude.auto_switch', true);
    $this->pessoal->update(['limited_until' => now()->addHour()]);

    reportLimit()->assertOk();

    expect($this->project->fresh()->claude_account_id)->toBeNull();
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('assistente também troca de conta e continua o que estava respondendo, sem avisar a si mesmo', function () {
    Queue::fake();
    Setting::put('claude.auto_switch', true);
    $this->project->update(['kind' => Project::KIND_ASSISTANT]);

    reportLimit()->assertOk();
    (new HandleUsageLimit($this->session, LIMIT_MSG))->handle(app(AccountFailover::class));

    expect($this->project->fresh()->claude_account_id)->toBe($this->pessoal->id);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/spawn")
        && $r['account'] === 'pessoal' && $r['initial_prompt'] === 'continue');
    Queue::assertNotPushed(NotifyAssistant::class);
});

it('liga e desliga a troca automática em Configurações', function () {
    $this->putJson(route('claude-accounts.auto'), ['enabled' => true])->assertJsonPath('auto_switch', true);
    $this->putJson(route('claude-accounts.auto'), ['enabled' => false])->assertJsonPath('auto_switch', false);
});

it('exige o token do Cockpit', function () {
    $this->postJson('/api/agent-sessions/'.$this->session->id.'/limit', ['message' => LIMIT_MSG])->assertUnauthorized();
});

it('avisa o assistente qual projeto bateu no limite e pra qual conta foi', function () {
    Queue::fake([NotifyAssistant::class]);
    Setting::put('claude.auto_switch', true);

    reportLimit()->assertOk();

    Queue::assertPushed(NotifyAssistant::class, fn ($job) => $job->agentSessionId === $this->session->id
        && str_contains((string) $job->notice, 'Loja') && str_contains((string) $job->notice, 'Pessoal'));
});

it('sem conta livre, o aviso ao assistente diz que o projeto parou', function () {
    Queue::fake([NotifyAssistant::class]);

    reportLimit()->assertOk();

    Queue::assertPushed(NotifyAssistant::class, fn ($job) => str_contains((string) $job->notice, 'parou'));
});
