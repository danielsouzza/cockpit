<?php

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Events\AssistantReplied;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

// Contas do Claude e o assistente: ele segue a conta livre (nunca fica
// preso numa conta), trocar a principal vale na hora e, com todas no
// limite, ele avisa pelo canal e volta sozinho quando uma conta libera.
const ACCOUNT_LIMIT = "You've hit your 5-hour limit · resets 5:30pm (UTC)";

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    // Hora fixa: o aviso diz "resets 5:30pm (UTC)", que aqui é amanhã.
    $this->travelTo(CarbonImmutable::parse('2026-12-03 19:00:00', 'UTC'));
    Setting::put(AccountFailover::SETTING, true);
    $this->loggedIn = ['default' => true, 'pessoal' => true, 'aguia' => true, 'reserva' => false];
    $this->live = [];
    Http::fake(fn (Request $request) => match (true) {
        str_ends_with($request->url(), '/sessions') => Http::response(['live' => $this->live]),
        (bool) preg_match('~/accounts/([a-z0-9-]+)$~', $request->url(), $m) && $request->method() === 'GET' => Http::response(['logged_in' => $this->loggedIn[$m[1]] ?? false]),
        default => Http::response(['status' => 'spawned', 'ok' => true]),
    });

    $this->default = ClaudeAccount::primary();
    $this->pessoal = ClaudeAccount::create(['slug' => 'pessoal', 'name' => 'pessoal']);
    $this->aguia = ClaudeAccount::create(['slug' => 'aguia', 'name' => 'aguia']);
    ClaudeAccount::create(['slug' => 'reserva', 'name' => 'reserva']);

    $this->assistant = Project::create(['name' => 'Assistente', 'slug' => 'assistente', 'path' => '/tmp/assistant-'.uniqid(), 'kind' => Project::KIND_ASSISTANT]);
    $this->assistantSession = $this->assistant->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_account_id' => $this->default->id, 'claude_session_id' => 'a1', 'summary' => '(WhatsApp) teste']);
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->projectSession = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_account_id' => $this->default->id, 'claude_session_id' => 'p1']);
});

function hitLimit(AgentSession $session, string $message = ACCOUNT_LIMIT)
{
    return test()->withToken('secret')->postJson("/api/agent-sessions/{$session->id}/limit", ['message' => $message])->assertOk();
}

function spawnsOf(AgentSession $session): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), "/sessions/{$session->id}/spawn"))
        ->map(fn (Request $r) => $r->data())->values()->all();
}

function limitAll(...$accounts): void
{
    foreach ($accounts as $account) {
        $account->update(['limited_until' => now()->addHours(2)]);
    }
}

describe('conta do assistente', function () {
    it('a principal, quando livre', function () {
        expect($this->assistant->claudeAccount()->id)->toBe($this->default->id);
    });

    it('principal no limite: a primeira livre e logada (principal primeiro, depois por nome)', function () {
        limitAll($this->default);
        expect($this->assistant->claudeAccount()->id)->toBe($this->aguia->id);

        $this->loggedIn['aguia'] = false;
        expect($this->assistant->claudeAccount()->id)->toBe($this->pessoal->id);
    });

    it('principal livre mas deslogada: a próxima logada', function () {
        $this->loggedIn['default'] = false;

        expect($this->assistant->claudeAccount()->id)->toBe($this->aguia->id);
    });

    it('todas no limite: a principal', function () {
        limitAll($this->default, $this->pessoal, $this->aguia);

        expect($this->assistant->claudeAccount()->id)->toBe($this->default->id);
    });

    it('troca automática desligada: sempre a principal', function () {
        Setting::put(AccountFailover::SETTING, false);
        limitAll($this->default);

        expect($this->assistant->claudeAccount()->id)->toBe($this->default->id);
    });

    it('conta fixada por troca antiga não prende mais o assistente', function () {
        $this->assistant->update(['claude_account_id' => $this->aguia->id]);

        expect($this->assistant->fresh()->claudeAccount()->id)->toBe($this->default->id);
    });
});

describe('assistente bate no limite', function () {
    it('com conta livre: reabre nela continuando, sem fixar conta no projeto', function () {
        hitLimit($this->assistantSession);

        expect($this->default->fresh()->isLimited())->toBeTrue()
            ->and($this->assistant->fresh()->claude_account_id)->toBeNull()
            ->and($this->assistantSession->fresh()->limited_at)->toBeNull()
            ->and(spawnsOf($this->assistantSession)[0])->toMatchArray(['account' => 'aguia', 'initial_prompt' => '(WhatsApp) continue de onde parou', 'restart' => true]);
    });

    it('sem conta livre: fica esperando e avisa uma vez pelo canal de onde veio a mensagem', function () {
        Event::fake([AssistantReplied::class]);
        limitAll($this->pessoal, $this->aguia);
        $this->aguia->update(['limited_until' => now()->addMinutes(30)]);

        hitLimit($this->assistantSession);
        hitLimit($this->assistantSession);

        expect($this->assistantSession->fresh()->limited_at)->not->toBeNull()
            ->and(spawnsOf($this->assistantSession))->toBe([]);
        Event::assertDispatchedTimes(AssistantReplied::class, 1);
        Event::assertDispatched(AssistantReplied::class, fn ($e) => $e->prompt === '(WhatsApp) teste'
            && str_contains($e->text, 'todas as contas do Claude estão no limite')
            && str_contains($e->text, now()->addMinutes(30)->setTimezone(config('app.timezone'))->format('H:i'))
            && str_contains($e->text, 'aguia'));
    });
});

describe('volta sozinho quando uma conta libera', function () {
    it('projeto sem conta livre fica esperando, sem falar pelos canais', function () {
        Event::fake([AssistantReplied::class]);
        limitAll($this->pessoal, $this->aguia);

        hitLimit($this->projectSession);

        Event::assertNotDispatched(AssistantReplied::class);

        expect($this->projectSession->fresh()->limited_at)->not->toBeNull()->and(spawnsOf($this->projectSession))->toBe([]);
    });

    it('conta libera em menos de 1h: assistente e projeto voltam na conta livre, continuando', function () {
        Queue::fake([NotifyAssistant::class]);
        $this->pessoal->update(['limited_until' => now()->addMinutes(40)]);
        $this->aguia->update(['limited_until' => now()->addMinutes(40)]);
        hitLimit($this->assistantSession);
        hitLimit($this->projectSession);

        $this->artisan('cockpit:resume-limited')->assertOk();
        expect(spawnsOf($this->assistantSession))->toBe([]);

        $this->travel(45)->minutes();
        $this->artisan('cockpit:resume-limited')->assertOk();

        expect(spawnsOf($this->assistantSession)[0])->toMatchArray(['initial_prompt' => '(WhatsApp) continue de onde parou', 'restart' => true])
            ->and($this->assistantSession->fresh()->limited_at)->toBeNull()
            ->and(spawnsOf($this->projectSession)[0]['initial_prompt'])->toBe('continue')
            ->and($this->projectSession->fresh()->limited_at)->toBeNull();
        Queue::assertPushed(NotifyAssistant::class, fn ($job) => str_contains((string) $job->notice, 'Loja') && str_contains((string) $job->notice, 'voltou'));
    });

    // Volta com a conversa inteira e o cache já vencido, regravando tudo, e
    // continua trabalho que o usuário pode nem querer mais (03/12, 21h:
    // 813 mil tokens regravados num "continue" automático).
    it('parado há mais de 1h: o projeto não volta sozinho; o assistente pergunta ao usuário, uma vez', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->assistantSession);
        hitLimit($this->projectSession);

        $this->travel(3)->hours();
        $this->artisan('cockpit:resume-limited')->assertOk();
        $this->artisan('cockpit:resume-limited')->assertOk();

        expect(spawnsOf($this->assistantSession)[0])->toMatchArray(['initial_prompt' => '(WhatsApp) continue de onde parou'])
            ->and(spawnsOf($this->projectSession))->toBe([])
            ->and($this->projectSession->fresh()->limited_at)->not->toBeNull();
        Queue::assertPushed(NotifyAssistant::class, fn ($job) => str_contains((string) $job->notice, 'Loja')
            && str_contains((string) $job->notice, 'Pergunte')
            && str_contains((string) $job->notice, 'aguia')
            && str_contains((string) $job->notice, 'trocar_conta'));
        expect(Queue::pushed(NotifyAssistant::class, fn ($job) => str_contains((string) $job->notice, 'Pergunte')))->toHaveCount(1);
    });

    it('o aviso cita a tarefa que ficou aberta, não a concluída', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        $done = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'ler o log', 'status' => AssistantTask::STATUS_DONE]);
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'corrigir o login', 'status' => AssistantTask::STATUS_PENDING]);
        hitLimit($this->projectSession);

        $this->travel(3)->hours();
        $this->artisan('cockpit:resume-limited')->assertOk();

        Queue::assertPushed(NotifyAssistant::class, fn ($job) => str_contains((string) $job->notice, "(tarefa #{$task->id} aberta)"));
    });

    it('limite de 1h vem da config', function () {
        config(['cockpit.resume_auto_within' => 240]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->projectSession);

        $this->travel(3)->hours();
        $this->artisan('cockpit:resume-limited')->assertOk();

        expect(spawnsOf($this->projectSession)[0]['initial_prompt'])->toBe('continue');
    });

    it('retomado por um prompt novo (usuário ou assistente), deixa de esperar; atividade atrasada do turno cortado não conta', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->projectSession);
        $event = fn (array $body) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'p1', ...$body])->assertCreated();

        $event(['status' => 'running', 'hook_event' => 'PostToolUse']);
        expect($this->projectSession->fresh()->limited_at)->not->toBeNull();

        $event(['status' => 'running', 'hook_event' => 'UserPromptSubmit']);
        expect($this->projectSession->fresh()->limited_at)->toBeNull();
    });

    it('aviso do Cockpit que entra no assistente parado não tira da espera (ele não voltaria sozinho)', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->assistantSession);
        $event = fn (array $body) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'running', 'hook_event' => 'UserPromptSubmit', ...$body])->assertCreated();

        $event(['summary' => '[Cockpit] O projeto Loja terminou.']);
        expect($this->assistantSession->fresh()->limited_at)->not->toBeNull();

        $event(['summary' => '[Cockpit] 2 avisos: 1. a 2. b']);
        expect($this->assistantSession->fresh()->limited_at)->not->toBeNull();

        // Tarefa mandada a um projeto ([Cockpit #N]) é prompt de verdade.
        $event(['summary' => '(WhatsApp) tenta de novo']);
        expect($this->assistantSession->fresh()->limited_at)->toBeNull();
    });

    it('o mesmo limite repetido durante a espera não muda a hora da parada', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->projectSession);
        $since = $this->projectSession->fresh()->limited_at;

        $this->travel(1)->minutes();
        hitLimit($this->projectSession);

        expect($this->projectSession->fresh()->limited_at->equalTo($since))->toBeTrue();
    });

    it('o mesmo limite repetido depois de um prompt novo volta a marcar a espera', function () {
        Queue::fake([NotifyAssistant::class]);
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->assistantSession);
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'running', 'hook_event' => 'UserPromptSubmit', 'summary' => '(WhatsApp) tenta de novo'])->assertCreated();
        expect($this->assistantSession->fresh()->limited_at)->toBeNull();

        hitLimit($this->assistantSession);

        expect($this->assistantSession->fresh()->limited_at)->not->toBeNull();
        $this->travel(3)->hours();
        $this->artisan('cockpit:resume-limited')->assertOk();
        expect(spawnsOf($this->assistantSession))->not->toBe([]);
    });

    it('roda a cada minuto pelo agendador', function () {
        $events = collect(app(Schedule::class)->events());

        expect($events->first(fn ($e) => str_contains($e->command ?? '', 'cockpit:resume-limited'))?->expression)->toBe('* * * * *');
    });

    it('"Liberar" uma conta tira o limite e retoma na hora', function () {
        limitAll($this->pessoal, $this->aguia);
        $this->pessoal->update(['limit_message' => ACCOUNT_LIMIT]);
        hitLimit($this->assistantSession);

        $accounts = $this->postJson(route('claude-accounts.release', $this->pessoal))->assertOk()->json('accounts');

        expect(collect($accounts)->firstWhere('slug', 'pessoal')['limited_until'])->toBeNull();

        expect($this->pessoal->fresh()->limited_until)->toBeNull()
            ->and($this->pessoal->fresh()->limit_message)->toBeNull()
            ->and(spawnsOf($this->assistantSession)[0])->toMatchArray(['account' => 'pessoal', 'initial_prompt' => '(WhatsApp) continue de onde parou']);
    });

    it('troca automática desligada: o projeto volta na própria conta quando ela libera', function () {
        Setting::put(AccountFailover::SETTING, false);
        hitLimit($this->projectSession);
        expect($this->projectSession->fresh()->limited_at)->not->toBeNull();

        $this->postJson(route('claude-accounts.release', $this->default))->assertOk();

        expect(spawnsOf($this->projectSession)[0])->toMatchArray(['account' => 'default', 'initial_prompt' => 'continue'])
            ->and($this->project->fresh()->claude_account_id)->toBeNull();
    });
});

it('troca automática desligada: com a própria conta no limite, o projeto espera, mesmo com outra livre', function () {
    Setting::put(AccountFailover::SETTING, false);
    hitLimit($this->projectSession);

    $this->artisan('cockpit:resume-limited')->assertOk();

    expect(spawnsOf($this->projectSession))->toBe([])
        ->and($this->projectSession->fresh()->limited_at)->not->toBeNull()
        ->and($this->project->fresh()->claude_account_id)->toBeNull();
});

it('projeto fixado que bate no limite vai pra principal livre antes das outras', function () {
    $this->pessoal->update(['is_primary' => true]);
    $this->default->update(['is_primary' => false]);
    $this->project->update(['claude_account_id' => $this->aguia->id]);
    $this->projectSession->update(['claude_account_id' => $this->aguia->id]);

    hitLimit($this->projectSession);

    expect($this->project->fresh()->claude_account_id)->toBe($this->pessoal->id)
        ->and(spawnsOf($this->projectSession)[0]['account'])->toBe('pessoal');
});

describe('trocar a principal', function () {
    it('o assistente e os projetos sem conta fixa reabrem na nova; os fixados não', function () {
        $fixed = Project::create(['name' => 'Fixo', 'slug' => 'fixo', 'path' => '/tmp/fixo-'.uniqid(), 'claude_account_id' => $this->aguia->id]);
        $fixedSession = $fixed->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->aguia->id]);
        $this->live = [(string) $this->assistantSession->id, (string) $this->projectSession->id, (string) $fixedSession->id];

        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk()
            ->assertJsonPath('switched', 2)->assertJsonPath('pending', 0);

        expect(spawnsOf($this->assistantSession)[0])->toMatchArray(['account' => 'pessoal', 'restart' => true, 'initial_prompt' => null])
            ->and(spawnsOf($this->projectSession)[0]['account'])->toBe('pessoal')
            ->and(spawnsOf($fixedSession))->toBe([]);
    });

    it('não reabre: fixado rodando em outra conta, seguidor já na nova, instância de pai fixado', function () {
        $fixed = Project::create(['name' => 'Fixo', 'slug' => 'fixo', 'path' => '/tmp/fixo-'.uniqid(), 'claude_account_id' => $this->aguia->id]);
        $fixedSession = $fixed->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->default->id]);
        $instance = Project::create(['name' => 'Fixo #2', 'slug' => 'fixo-2', 'path' => '/tmp/fixo2-'.uniqid(), 'parent_project_id' => $fixed->id, 'is_worktree' => true]);
        $instanceSession = $instance->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->default->id]);
        $this->projectSession->update(['claude_account_id' => $this->pessoal->id]);
        $this->live = [(string) $fixedSession->id, (string) $instanceSession->id, (string) $this->projectSession->id];

        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk()->assertJsonPath('switched', 0);

        expect(spawnsOf($fixedSession))->toBe([])->and(spawnsOf($instanceSession))->toBe([])->and(spawnsOf($this->projectSession))->toBe([]);
    });

    it('o assistente com conta fixa velha segue a principal mesmo assim', function () {
        $this->assistant->update(['claude_account_id' => $this->aguia->id]);
        $this->live = [(string) $this->assistantSession->id];

        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk()->assertJsonPath('switched', 1);

        expect(spawnsOf($this->assistantSession)[0]['account'])->toBe('pessoal');
    });

    it('sem terminal aberto, nada reabre', function () {
        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk()->assertJsonPath('switched', 0);

        expect(spawnsOf($this->assistantSession))->toBe([]);
    });

    it('no meio de uma resposta: não interrompe, troca quando o turno termina', function () {
        $this->assistantSession->update(['status' => AgentSession::STATUS_RUNNING]);
        $this->live = [(string) $this->assistantSession->id];

        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk()->assertJsonPath('pending', 1);
        expect(spawnsOf($this->assistantSession))->toBe([])->and($this->assistantSession->fresh()->restart_pending)->toBeTrue();

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'awaiting_review'])->assertCreated();

        expect(spawnsOf($this->assistantSession)[0])->toMatchArray(['account' => 'pessoal', 'restart' => true, 'initial_prompt' => null])
            ->and($this->assistantSession->fresh()->restart_pending)->toBeFalse();
    });

    it('fim de turno sem troca pendente não reabre nada', function () {
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'awaiting_review'])->assertCreated();
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'p1', 'status' => 'idle'])->assertCreated();

        expect(spawnsOf($this->assistantSession))->toBe([])->and(spawnsOf($this->projectSession))->toBe([]);
    });

    it('evento que não termina o turno não reabre', function () {
        $this->assistantSession->update(['status' => AgentSession::STATUS_RUNNING, 'restart_pending' => true]);

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->path, 'session_id' => 'a1', 'status' => 'running'])->assertCreated();

        expect(spawnsOf($this->assistantSession))->toBe([])->and($this->assistantSession->fresh()->restart_pending)->toBeTrue();
    });

    it('parado por limite: retoma na nova continuando', function () {
        limitAll($this->pessoal, $this->aguia);
        hitLimit($this->assistantSession);
        $this->pessoal->update(['limited_until' => null]);
        $this->live = [(string) $this->assistantSession->id];

        $this->postJson(route('claude-accounts.primary', $this->pessoal))->assertOk();

        expect(spawnsOf($this->assistantSession))->toHaveCount(1)
            ->and(spawnsOf($this->assistantSession)[0])->toMatchArray(['account' => 'pessoal', 'initial_prompt' => '(WhatsApp) continue de onde parou']);
    });
});

it('a fixação velha do assistente é apagada pela migration', function () {
    $this->assistant->update(['claude_account_id' => $this->aguia->id]);

    $migration = require database_path('migrations/'.collect(scandir(database_path('migrations')))->first(fn ($f) => str_contains($f, 'unpin_assistant_claude_account')));
    $migration->up();

    expect($this->assistant->fresh()->claude_account_id)->toBeNull()
        ->and(app(ClaudeAccounts::class)->forAssistant()->id)->toBe($this->default->id);
});
