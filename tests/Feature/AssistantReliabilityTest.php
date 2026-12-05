<?php

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\WhatsApp\WhatsAppBridge;
use App\Events\AgentSessionUpdated;
use App\Jobs\FlushAssistantNotices;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Mensagens e canais do assistente: entrada que não se mistura, interromper
// de verdade, aviso que não se perde com ele fechado, resposta que volta ao
// canal depois do limite, pedidos sem estado preso e canais que não engolem
// falha em silêncio.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir, 'cockpit.whatsapp.url' => 'http://whatsapp:8093']);
    Process::fake();
    Sleep::fake();
    $this->live = [];
    $this->chat = true;
    $this->inputOk = true;
    $this->onSend = fn () => null;
    $this->whatsapp = fn () => Http::response(['sent' => true]);
    Http::fake(fn (Request $r) => match (true) {
        str_starts_with($r->url(), 'http://whatsapp:8093') => ($this->whatsapp)($r),
        str_ends_with($r->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_ends_with($r->url(), '/prompt') => (($this->onSend)() ?? Http::response(['ok' => $this->chat])),
        str_ends_with($r->url(), '/interrupt') => Http::response(['ok' => true]),
        str_ends_with($r->url(), '/input') => Http::response(['ok' => $this->inputOk]),
        (bool) preg_match('~/accounts/[a-z0-9-]+$~', $r->url()) => Http::response(['logged_in' => true]),
        default => Http::response(['status' => $this->spawnStatus, 'ok' => true]),
    });
    $this->spawnStatus = 'already_running';
    $this->assistant = app(AssistantWorkspace::class)->session();
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_session_id' => 'p1']);
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** Chamadas ao runner num caminho: [sessão, corpo]. */
function runnerCalls(string $suffix): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), $suffix))
        ->map(fn (Request $r) => [(int) explode('/', parse_url($r->url(), PHP_URL_PATH))[2], $r->data()])->values()->all();
}

describe('entrada que não se mistura', function () {
    it('no chat, a mensagem vai inteira numa chamada só (texto e envio juntos)', function () {
        app(AssistantWorkspace::class)->send('(WhatsApp) oi');

        expect(runnerCalls('/prompt'))->toBe([[$this->assistant->id, ['text' => '(WhatsApp) oi', 'attachments' => []]]])
            ->and(runnerCalls('/input'))->toBe([]);
    });

    it('instrução pra projeto também', function () {
        app(DispatchSessionService::class)->deliver($this->session, '[Cockpit #3] faça X');

        expect(runnerCalls('/prompt'))->toHaveCount(1)
            ->and(runnerCalls('/input'))->toBe([]);
    });

    it('terminal (sem chat): digita o texto e o Enter', function () {
        $this->chat = false;

        app(AssistantWorkspace::class)->send('oi');

        expect(array_column(array_column(runnerCalls('/input'), 1), 'data'))->toBe(['oi', "\r"]);
    });
});

describe('interromper de verdade', function () {
    it('o dock pede ao runner pra interromper o turno (não manda Esc pro texto)', function () {
        $this->assistant->update(['status' => AgentSession::STATUS_RUNNING]);

        expect(app(AssistantWorkspace::class)->interrupt())->toBeTrue()
            ->and(runnerCalls('/interrupt'))->toHaveCount(1)
            ->and(runnerCalls('/input'))->toBe([])
            ->and($this->assistant->fresh()->status)->toBe(AgentSession::STATUS_IDLE);
    });

    it('o runner avisa quando um turno é interrompido (Parar do painel): a sessão sai de "rodando"', function () {
        Event::fake([AgentSessionUpdated::class]);
        $this->assistant->update(['status' => AgentSession::STATUS_RUNNING, 'activity' => 'Pensando…']);

        $this->postJson("/api/agent-sessions/{$this->assistant->id}/interrupted")->assertUnauthorized();
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->assistant->id}/interrupted")->assertOk();

        expect($this->assistant->fresh()->status)->toBe(AgentSession::STATUS_IDLE)
            ->and($this->assistant->fresh()->activity)->toBeNull();
        Event::assertDispatched(AgentSessionUpdated::class, fn ($e) => $e->hookEvent === 'Interrupt');
    });

    it('sessão que já tinha terminado não muda', function () {
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/interrupted")->assertOk();

        expect($this->session->fresh()->status)->toBe(AgentSession::STATUS_AWAITING_REVIEW);
    });
});

describe('aviso não se perde com o assistente fechado', function () {
    beforeEach(function () {
        Queue::fake([FlushAssistantNotices::class]);
        $this->notify = fn (string $notice) => (new NotifyAssistant($this->session->id, 'limit', null, $notice))->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
        $this->flush = fn () => (new FlushAssistantNotices)->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
    });

    it('fechado: guarda; quando ele abre, entrega', function () {
        ($this->notify)('Tarefa #3 terminou.');
        ($this->flush)();
        expect(runnerCalls('/prompt'))->toBe([]);

        $this->live = [(string) $this->assistant->id];
        ($this->flush)();

        expect(array_column(array_column(runnerCalls('/prompt'), 1), 'text'))->toBe(['[Cockpit] Tarefa #3 terminou.']);
    });

    it('abrir o assistente agenda a entrega do que ficou guardado', function () {
        ($this->notify)('Tarefa #3 terminou.');
        ($this->flush)();
        Queue::fake([FlushAssistantNotices::class]);
        $this->spawnStatus = 'spawned';

        app(DispatchSessionService::class)->ensureSpawned($this->assistant);

        Queue::assertPushed(FlushAssistantNotices::class);
    });

    it('nada guardado: abrir o assistente não agenda envio', function () {
        Queue::fake([FlushAssistantNotices::class]);

        app(DispatchSessionService::class)->ensureSpawned($this->assistant);

        Queue::assertNotPushed(FlushAssistantNotices::class);
    });

    it('abrir um projeto não agenda nada', function () {
        ($this->notify)('Tarefa #3 terminou.');
        ($this->flush)();
        Queue::fake([FlushAssistantNotices::class]);
        $this->spawnStatus = 'spawned';

        app(DispatchSessionService::class)->ensureSpawned($this->session);

        Queue::assertNotPushed(FlushAssistantNotices::class);
    });

    it('guardado há mais de 12 h não vale mais', function () {
        ($this->notify)('Velho.');
        $this->travel(11)->hours();
        ($this->notify)('Novo.');
        $this->travel(2)->hours();
        $this->live = [(string) $this->assistant->id];

        ($this->flush)();

        expect(array_column(array_column(runnerCalls('/prompt'), 1), 'text'))->toBe(['[Cockpit] Novo.']);
    });

    it('aviso que chega durante um envio que falhou sai depois dos que já estavam', function () {
        $this->live = [(string) $this->assistant->id];
        $this->chat = false;
        $this->inputOk = false;
        ($this->notify)('Primeiro.');
        $this->onSend = function () {
            $this->onSend = fn () => null;
            $this->travel(1)->seconds();
            ($this->notify)('Segundo.');
        };

        ($this->flush)();
        $this->chat = true;
        ($this->flush)();

        expect(collect(runnerCalls('/prompt'))->map(fn ($c) => $c[1]['text'])->last())->toBe("[Cockpit] 2 avisos:\n1. Primeiro.\n2. Segundo.");
    });

    it('o envio falhou: guarda pra próxima', function () {
        $this->live = [(string) $this->assistant->id];
        $this->chat = false;
        $this->inputOk = false;
        ($this->notify)('Tarefa #3 terminou.');

        ($this->flush)();
        $this->chat = true;
        ($this->flush)();

        expect(collect(runnerCalls('/prompt'))->map(fn ($c) => $c[1]['text'])->filter(fn ($t) => $t === '[Cockpit] Tarefa #3 terminou.')->count())->toBe(3);
    });
});

describe('volta do limite com a origem', function () {
    beforeEach(function () {
        Setting::put(AccountFailover::SETTING, true);
        ClaudeAccount::primary();
        ClaudeAccount::create(['slug' => 'pessoal', 'name' => 'Pessoal']);
        $this->limit = fn () => $this->withToken('secret')->postJson("/api/agent-sessions/{$this->assistant->id}/limit", ['message' => "You've hit your 5-hour limit · resets 5:30pm (UTC)"])->assertOk();
    });

    it('pergunta do WhatsApp: a volta leva a marca e a resposta vai pro WhatsApp', function () {
        $this->assistant->update(['summary' => '(WhatsApp) tenta de novo']);

        ($this->limit)();

        expect(collect(runnerCalls('/spawn'))->last()[1]['initial_prompt'])->toBe('(WhatsApp) continue de onde parou');
    });

    it('turno aberto por aviso do Cockpit: "continue" (aviso não tem canal de volta)', function () {
        $this->assistant->update(['summary' => '[Cockpit] O projeto Loja terminou.']);

        ($this->limit)();

        expect(collect(runnerCalls('/spawn'))->last()[1]['initial_prompt'])->toBe('continue');
    });

    it('pergunta da tela: "continue" como antes', function () {
        $this->assistant->update(['summary' => 'como está a Loja?']);

        ($this->limit)();

        expect(collect(runnerCalls('/spawn'))->last()[1]['initial_prompt'])->toBe('continue');
    });
});

describe('pedidos sem estado preso', function () {
    it('runner caiu: a sessão morta tem os pedidos cancelados (senão o projeto fica travado)', function () {
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT, 'transcript_path' => '/tmp/t.jsonl']);
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        app(SessionLiveness::class)->reconcile();

        expect($approval->fresh()->status)->toBe(Approval::CANCELLED);
    });

    it('respondido por dois lugares ao mesmo tempo: vale o primeiro', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        $stale = Approval::find($approval->id);

        app(Approvals::class)->answer($approval, ['decision' => 'allow']);

        expect(fn () => app(Approvals::class)->answer($stale, ['decision' => 'deny']))->toThrow(RuntimeException::class)
            ->and($approval->fresh()->hook_output['hookSpecificOutput']['decision']['behavior'] ?? $approval->fresh()->hook_output['hookSpecificOutput']['permissionDecision'] ?? null)->not->toBe('deny');
    });

    it('vencido não é respondido depois', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        $stale = Approval::find($approval->id);
        app(Approvals::class)->expire($approval);

        expect(fn () => app(Approvals::class)->answer($stale, ['decision' => 'allow']))->toThrow(RuntimeException::class)
            ->and($approval->fresh()->status)->toBe(Approval::EXPIRED);
    });

    it('recusar uma pergunta nega a ferramenta', function () {
        $approval = app(Approvals::class)->create($this->project, 'question', 'AskUserQuestion', ['tool_input' => ['questions' => [['question' => 'Qual?']]]]);

        app(Approvals::class)->answer($approval, ['decision' => 'deny', 'message' => 'Não quero agora.']);

        expect($approval->fresh()->hook_output['hookSpecificOutput']['permissionDecision'])->toBe('deny');
    });
});

describe('um plano por vez no projeto', function () {
    it('outro plano aberto: o novo entra na fila em vez de abrir junto', function (string $status) {
        $first = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'plano A', 'mode' => AssistantTask::MODE_PLAN, 'status' => $status]);

        $this->withToken('secret')->postJson("/api/assistant/projects/{$this->project->id}/instructions", ['text' => 'plano B', 'mode' => 'plan'])->assertSuccessful();

        $second = AssistantTask::query()->where('instruction', 'plano B')->first();
        expect($second->status)->toBe(AssistantTask::STATUS_QUEUED)
            ->and(runnerCalls('/spawn'))->toBe([])
            ->and($first->fresh()->status)->toBe($status);
    })->with([AssistantTask::STATUS_PLANNING, AssistantTask::STATUS_APPROVED, AssistantTask::STATUS_EXECUTING]);
});

describe('canais não engolem falha', function () {
    it('WhatsApp fora do ar: tenta de novo e registra', function () {
        Log::spy();
        $calls = 0;
        $this->whatsapp = function () use (&$calls) {
            $calls++;

            return Http::response([], 503);
        };

        app(WhatsAppBridge::class)->reply('Pronto.', 'reply');

        expect($calls)->toBe(2);
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => str_contains($msg, 'WhatsApp'))->once();
    });

    it('WhatsApp volta na segunda: sem registro', function () {
        Log::spy();
        $calls = 0;
        $this->whatsapp = function () use (&$calls) {
            return ++$calls === 1 ? Http::response([], 503) : Http::response(['sent' => true]);
        };

        app(WhatsAppBridge::class)->reply('Pronto.', 'reply');

        expect($calls)->toBe(2);
        Log::shouldNotHaveReceived('warning');
    });
});

describe('sino do dock: avisos dos projetos desligados', function () {
    beforeEach(function () {
        Queue::fake([FlushAssistantNotices::class]);
        $this->live = [(string) $this->assistant->id];
        $this->notify = fn (string $status, ?int $taskId = null, ?string $notice = null) => (new NotifyAssistant($this->session->id, $status, $taskId, $notice))->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
        $this->flush = fn () => (new FlushAssistantNotices)->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
        $this->texts = fn () => array_column(array_column(runnerCalls('/prompt'), 1), 'text');
    });

    it('ligado por padrão: o aviso chega', function () {
        ($this->notify)('limit', null, 'Loja parou no limite.');
        ($this->flush)();

        expect(($this->texts)())->toBe(['[Cockpit] Loja parou no limite.']);
    });

    it('desligado: aviso que ele não pediu não chega; resultado de tarefa dele chega', function () {
        $this->withoutMiddleware()->postJson('/assistant/notices', ['on' => false])->assertOk()->assertJson(['on' => false]);
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'faz X', 'status' => AssistantTask::STATUS_DONE, 'reply' => 'feito']);

        ($this->notify)('limit', null, 'Loja parou no limite.');
        ($this->notify)(AgentSession::STATUS_NEEDS_INPUT);
        ($this->notify)(AgentSession::STATUS_AWAITING_REVIEW, $task->id);
        ($this->flush)();

        expect(($this->texts)())->toHaveCount(1)
            ->and(($this->texts)()[0])->toContain("Tarefa #{$task->id}")->not->toContain('limite');
    });
});
