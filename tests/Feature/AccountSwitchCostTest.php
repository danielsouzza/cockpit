<?php

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantWorkspace;
use App\Jobs\CompactSession;
use App\Jobs\FlushAssistantNotices;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Troca de conta regrava o contexto inteiro na conta nova (o cache é por
// conta). O Cockpit lê o uso de cada conta (rate_limit_event, o painel da
// extensão do VSCode), compacta as conversas grandes na conta velha antes
// de ela acabar, troca pra conta com mais folga e não gasta turno do
// assistente com sessão que não é dele.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir]);
    Process::fake();
    Sleep::fake();
    $this->live = [];
    $this->loggedIn = [];
    Http::fake(fn (Request $r) => match (true) {
        str_ends_with($r->url(), '/sessions') => Http::response(['live' => $this->live]),
        (bool) preg_match('~/accounts/([a-z0-9-]+)$~', $r->url(), $m) => Http::response(['logged_in' => $this->loggedIn[$m[1]] ?? true]),
        str_ends_with($r->url(), '/input') => Http::response(['ok' => true]),
        default => Http::response(['status' => 'spawned', 'ok' => true]),
    });
    $this->primary = ClaudeAccount::primary();
    $this->pessoal = ClaudeAccount::create(['slug' => 'pessoal', 'name' => 'Pessoal']);
    $this->project = Project::create(['name' => 'Tech Rios', 'slug' => 'tech-rios', 'path' => '/tmp/techrios-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_session_id' => 'abc', 'claude_account_id' => $this->pessoal->id, 'context_tokens' => 120000]);
    $this->live = [(string) $this->session->id];
    $this->resets = now()->addHours(3)->timestamp;
});

afterEach(fn () => File::deleteDirectory($this->dir));

function switchUsage(float $fiveHour, ?int $resets = null, ?float $surpassed = null, string $status = 'allowed'): array
{
    return [
        'status' => $status,
        'five_hour' => ['utilization' => $fiveHour, 'resets_at' => $resets ?? test()->resets, 'status' => $status, 'surpassed_threshold' => $surpassed],
        'seven_day' => ['utilization' => 0.2, 'resets_at' => now()->addDays(4)->timestamp, 'status' => 'allowed', 'surpassed_threshold' => null],
    ];
}

/** Como a conta guarda (só as janelas). */
function storedUsage(float $fiveHour): array
{
    return Arr::except(switchUsage($fiveHour), 'status');
}

function postUsage(AgentSession $session, array $usage)
{
    return test()->withToken('secret')->postJson("/api/agent-sessions/{$session->id}/usage", $usage);
}

function compactsTyped(): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), '/input') && $r['data'] !== "\r")
        ->map(fn (Request $r) => [(int) basename(dirname(parse_url($r->url(), PHP_URL_PATH))), $r['data']])->values()->all();
}

/** Conta com que a sessão reabriu depois do limite. */
function reopenedOn(): ?string
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])->last(fn (Request $r) => str_ends_with($r->url(), '/spawn'))?->data()['account'] ?? null;
}

describe('uso de cada conta', function () {
    it('o uso que o runner repassa fica na conta da sessão', function () {
        postUsage($this->session, switchUsage(0.42))->assertOk();

        expect($this->pessoal->fresh()->usage['five_hour']['utilization'])->toBe(0.42)
            ->and($this->pessoal->fresh()->usage['seven_day']['utilization'])->toBe(0.2)
            ->and(array_keys($this->pessoal->fresh()->usage))->toBe(['five_hour', 'seven_day'])
            ->and($this->pessoal->fresh()->usage_at)->not->toBeNull()
            ->and($this->primary->fresh()->usage)->toBeNull();
    });

    it('sessão sem conta gravada: a conta do projeto', function () {
        $this->session->update(['claude_account_id' => null]);

        postUsage($this->session, switchUsage(0.3))->assertOk();

        expect($this->primary->fresh()->usage['five_hour']['utilization'])->toBe(0.3);
    });

    it('só a janela que veio muda; a outra fica', function () {
        postUsage($this->session, switchUsage(0.42))->assertOk();
        postUsage($this->session, ['status' => 'allowed', 'five_hour' => ['utilization' => 0.5, 'resets_at' => $this->resets]])->assertOk();

        expect($this->pessoal->fresh()->usage['five_hour']['utilization'])->toBe(0.5)
            ->and($this->pessoal->fresh()->usage['seven_day']['utilization'])->toBe(0.2);
    });

    it('recusa sem token e com número torto', function () {
        $this->postJson("/api/agent-sessions/{$this->session->id}/usage", switchUsage(0.4))->assertUnauthorized();
        postUsage($this->session, ['five_hour' => ['utilization' => 'muito', 'resets_at' => 1]])->assertUnprocessable();
        postUsage($this->session, ['five_hour' => ['utilization' => 0.4]])->assertUnprocessable();
        postUsage($this->session, ['status' => 'talvez', 'five_hour' => ['utilization' => 0.4, 'resets_at' => 1]])->assertUnprocessable();
        postUsage($this->session, ['status' => 'allowed', 'five_hour' => null])->assertUnprocessable();
    });

    it('janela que já virou não conta', function () {
        $this->pessoal->update(['usage' => ['five_hour' => ['utilization' => 0.99, 'resets_at' => now()->subMinute()->timestamp], 'seven_day' => ['utilization' => 0.3, 'resets_at' => now()->addDay()->timestamp]]]);

        expect($this->pessoal->fresh()->usedShare())->toBe(0.3);

        $this->freezeTime();
        $this->pessoal->update(['usage' => ['five_hour' => ['utilization' => 0.99, 'resets_at' => now()->timestamp]]]);
        expect($this->pessoal->fresh()->usedShare())->toBe(0.0);

        $this->pessoal->update(['usage' => null]);
        expect($this->pessoal->fresh()->usedShare())->toBe(0.0);
    });

    it('a tela e o assistente veem o uso', function () {
        $this->pessoal->update(['usage' => storedUsage(0.72)]);
        $this->project->update(['claude_account_id' => $this->pessoal->id]);

        $pessoal = collect(app(ClaudeAccounts::class)->all())->firstWhere('slug', 'pessoal');
        expect($pessoal['usage']['five_hour']['utilization'])->toBe(0.72);

        $this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()
            ->assertJsonFragment(['claude_account_usage' => '5h: 72% · semana: 20%']);
    });
});

describe('compactar antes da troca, na conta velha', function () {
    it('conta perto do fim: a sessão ociosa grande compacta na hora; a pequena e a de fora não', function () {
        $small = Project::create(['name' => 'CRM', 'slug' => 'crm', 'path' => '/tmp/crm-'.uniqid()])
            ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->pessoal->id, 'context_tokens' => 20000]);
        $notLive = Project::create(['name' => 'Porto', 'slug' => 'porto', 'path' => '/tmp/porto-'.uniqid()])
            ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->pessoal->id, 'context_tokens' => 150000]);
        $otherAccount = Project::create(['name' => 'Navegantes', 'slug' => 'nav', 'path' => '/tmp/nav-'.uniqid()])
            ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_account_id' => $this->primary->id, 'context_tokens' => 150000]);
        $this->live = array_map('strval', [$this->session->id, $small->id, $otherAccount->id]);

        postUsage($this->session, switchUsage(0.86))->assertOk();

        expect(compactsTyped())->toBe([[$this->session->id, '/compact']]);
    });

    it('exatamente no limiar compacta', function () {
        postUsage($this->session, switchUsage(0.85))->assertOk();

        expect(compactsTyped())->toBe([[$this->session->id, '/compact']]);
    });

    it('abaixo do limiar não compacta', function () {
        postUsage($this->session, switchUsage(0.84))->assertOk();

        expect(compactsTyped())->toBe([]);
    });

    it('o aviso do servidor (limiar passado) também conta', function () {
        postUsage($this->session, switchUsage(0.8, surpassed: 0.9, status: 'allowed_warning'))->assertOk();

        expect(compactsTyped())->toBe([[$this->session->id, '/compact']]);
    });

    it('uma vez por janela: o mesmo aviso de novo não compacta; janela nova, sim', function () {
        postUsage($this->session, switchUsage(0.86))->assertOk();
        postUsage($this->session, switchUsage(0.9))->assertOk();
        expect(compactsTyped())->toHaveCount(1);

        postUsage($this->session, switchUsage(0.9, resets: $this->resets + 5 * 3600))->assertOk();
        expect(compactsTyped())->toHaveCount(2);
    });

    it('sessão no meio de um turno: compacta quando o turno acaba, nunca no meio', function () {
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);

        postUsage($this->session, switchUsage(0.9))->assertOk();
        expect(compactsTyped())->toBe([]);

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'running'])->assertCreated();
        expect(compactsTyped())->toBe([]);

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review'])->assertCreated();
        expect(compactsTyped())->toBe([[$this->session->id, '/compact']]);

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review'])->assertCreated();
        expect(compactsTyped())->toHaveCount(1);
    });

    it('turno parado esperando o usuário (permissão) ainda não é fim de turno', function () {
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);
        postUsage($this->session, switchUsage(0.9))->assertOk();
        $event = fn (string $status) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => $status])->assertCreated();

        $event('needs_input');
        expect(compactsTyped())->toBe([]);

        $event('awaiting_review');
        expect(compactsTyped())->toBe([[$this->session->id, '/compact']]);
    });

    it('esperando o usuário também espera o turno acabar', function () {
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);

        postUsage($this->session, switchUsage(0.9))->assertOk();

        expect(compactsTyped())->toBe([]);
    });

    it('a compactação marcada não sai se a sessão começou outro turno até a fila rodar', function () {
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);
        postUsage($this->session, switchUsage(0.9))->assertOk();
        Queue::fake();

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review'])->assertCreated();
        $job = Queue::pushed(CompactSession::class)->first();
        $this->session->fresh()->update(['status' => AgentSession::STATUS_RUNNING]);
        $job->handle(app(DispatchSessionService::class));

        expect(compactsTyped())->toBe([]);
    });
});

describe('troca pra conta com mais folga', function () {
    beforeEach(function () {
        Setting::put(AccountFailover::SETTING, true);
        $this->session->update(['claude_account_id' => $this->primary->id]);
        $this->reserva = ClaudeAccount::create(['slug' => 'reserva', 'name' => 'Reserva']);
        $this->limit = fn () => $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/limit", ['message' => "You've hit your 5-hour limit · resets 5:30pm (UTC)"])->assertOk();
    });

    it('pula a conta quase no fim', function () {
        $this->pessoal->update(['usage' => storedUsage(0.95)]);
        $this->reserva->update(['usage' => storedUsage(0.2)]);

        ($this->limit)();

        expect(reopenedOn())->toBe($this->reserva->slug);
    });

    it('entre as com folga, a de menos uso', function () {
        $this->pessoal->update(['usage' => storedUsage(0.6)]);
        $this->reserva->update(['usage' => storedUsage(0.1)]);

        ($this->limit)();

        expect(reopenedOn())->toBe($this->reserva->slug);
    });

    it('quase no fim ainda serve se for a única livre', function () {
        $this->pessoal->update(['usage' => storedUsage(0.95)]);
        $this->reserva->update(['limited_until' => now()->addHour()]);

        ($this->limit)();

        expect(reopenedOn())->toBe($this->pessoal->slug);
    });

    it('a principal quase no fim perde pra uma com folga', function () {
        $this->primary->update(['is_primary' => false]);
        $this->pessoal->update(['is_primary' => true, 'usage' => storedUsage(0.9)]);
        $this->reserva->update(['usage' => storedUsage(0.5)]);

        ($this->limit)();

        expect(reopenedOn())->toBe($this->reserva->slug);
    });

    it('entre as com folga, a principal antes da de menos uso', function () {
        $this->primary->update(['is_primary' => false]);
        $this->reserva->update(['is_primary' => true, 'usage' => storedUsage(0.5)]);
        $this->pessoal->update(['usage' => storedUsage(0.1)]);

        ($this->limit)();

        expect(reopenedOn())->toBe($this->reserva->slug);
    });

    it('sem uso conhecido: pelo nome, como antes', function () {
        $alfa = ClaudeAccount::create(['slug' => 'alfa', 'name' => 'Alfa']);

        ($this->limit)();

        expect(reopenedOn())->toBe($alfa->slug);
    });
});

describe('aviso só de sessão que o Cockpit controla', function () {
    beforeEach(function () {
        Queue::fake([FlushAssistantNotices::class]);
        $this->assistant = app(AssistantWorkspace::class)->session();
        $this->notify = fn (string $status, ?string $notice = null) => (new NotifyAssistant($this->session->id, $status, null, $notice))->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
    });

    it('sessão de fora (ex.: Claude no VSCode na pasta do projeto) esperando o usuário não vira turno do assistente', function () {
        $this->live = [(string) $this->assistant->id];

        ($this->notify)(AgentSession::STATUS_NEEDS_INPUT);
        ($this->notify)('context', 'A conversa do projeto Tech Rios está com 700 mil tokens.');

        Queue::assertNotPushed(FlushAssistantNotices::class);
    });

    it('sessão do Cockpit esperando o usuário avisa, como antes', function () {
        $this->live = [(string) $this->assistant->id, (string) $this->session->id];

        ($this->notify)(AgentSession::STATUS_NEEDS_INPUT);

        Queue::assertPushed(FlushAssistantNotices::class, 1);
    });

    it('aviso de limite e de tarefa não dependem disso', function () {
        $this->live = [(string) $this->assistant->id];

        ($this->notify)('limit', 'O projeto Tech Rios bateu no limite.');

        Queue::assertPushed(FlushAssistantNotices::class, 1);
    });
});
