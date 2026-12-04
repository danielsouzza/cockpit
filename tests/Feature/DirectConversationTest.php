<?php

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\DirectConversation;
use App\Domain\Assistant\Telegram\TelegramSettings;
use App\Events\AssistantReplied;
use App\Events\DirectChatWaiting;
use App\Jobs\CheckDirectWait;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Conversa direta com o chat de um projeto: enquanto o usuário fala com ele,
// o assistente não fala daquele projeto (nem no Cockpit, nem nos canais).
// Se o chat fica esperando o usuário e ele não responde em 5 min, aí sim.
// Falando com o assistente, nada muda.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.assistant.dir' => $this->dir,
        'cockpit.telegram.api_url' => 'http://telegram.test',
    ]);
    Process::fake();
    Sleep::fake();
    Queue::fake([CheckDirectWait::class]);
    $this->live = [];
    Http::fake(fn (Request $r) => match (true) {
        str_starts_with($r->url(), 'http://telegram.test') => Http::response(['ok' => true, 'result' => ['message_id' => 501]]),
        str_ends_with($r->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_ends_with($r->url(), '/prompt') => Http::response(['ok' => true]),
        default => Http::response(['status' => 'already_running', 'ok' => true]),
    });
    $this->assistant = app(AssistantWorkspace::class)->session();
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_session_id' => 'p1']);
    // Os dois abertos pelo Cockpit (o runner conhece).
    $this->live = [(string) $this->assistant->id, (string) $this->session->id];

    $this->event = fn (array $body) => $this->withToken('secret')->postJson('/api/agent-events', [
        'project_path' => $this->project->path, 'session_id' => 'p1', ...$body,
    ])->assertCreated();
    $this->prompt = fn (string $text) => ($this->event)(['status' => 'running', 'hook_event' => 'UserPromptSubmit', 'summary' => $text]);
    $this->works = fn () => ($this->event)(['status' => 'running', 'hook_event' => 'PostToolUse']);
    $this->waits = fn () => ($this->event)(['status' => 'needs_input', 'hook_event' => 'PermissionRequest']);
    $this->finishes = fn () => ($this->event)(['status' => 'awaiting_review', 'hook_event' => 'Stop', 'last_message' => 'Pronto.']);

    // Roda, uma vez cada, as conferências agendadas cuja hora chegou.
    $this->ran = [];
    $this->checks = function () {
        foreach (Queue::pushed(CheckDirectWait::class)->values() as $i => $job) {
            if (! isset($this->ran[$i]) && ! now()->lt($job->delay)) {
                $this->ran[$i] = true;
                app()->call([$job, 'handle']);
            }
        }
    };
    $this->later = function (int $minutes = 5) {
        $this->travel($minutes)->minutes();
        ($this->checks)();
    };
});

afterEach(fn () => File::deleteDirectory($this->dir));

/** O que chegou ao assistente: os avisos do Cockpit digitados nele. */
function assistantNotices(): array
{
    return array_values(array_filter(sentTexts(), fn (string $t) => str_starts_with($t, '[Cockpit]')));
}

describe('falando direto com o chat do projeto', function () {
    it('o chat pede algo: o assistente não fica sabendo na hora', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();

        expect(assistantNotices())->toBe([]);
    });

    it('5 min sem resposta: o assistente avisa uma vez, e a conversa direta acaba', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();

        ($this->later)();
        ($this->later)();

        expect(assistantNotices())->toHaveCount(1)
            ->and(assistantNotices()[0])->toContain('Loja')->toContain('5 min')->toContain('esperando')
            ->and(substr_count(assistantNotices()[0], 'esperando o usuário decidir'))->toBe(1)
            ->and($this->session->fresh()->direct_at)->toBeNull();
    });

    it('antes dos 5 min: nada', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();

        $this->travel(4)->minutes();
        ($this->checks)();

        expect(assistantNotices())->toBe([]);
    });

    it('respondeu no chat antes dos 5 min: o lembrete não sai', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        $this->travel(2)->minutes();
        ($this->prompt)('pode seguir');

        ($this->later)();

        expect(assistantNotices())->toBe([]);
    });

    it('respondeu o pedido (o chat voltou a trabalhar): o lembrete não sai', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        ($this->works)();

        ($this->later)();

        expect(assistantNotices())->toBe([]);
    });

    it('outra espera dentro dos 5 min: um lembrete só, contado da última', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        $this->travel(3)->minutes();
        ($this->works)();
        ($this->waits)();

        ($this->later)(3);
        expect(assistantNotices())->toBe([]);

        ($this->later)(2);
        expect(assistantNotices())->toHaveCount(1);
    });

    it('o mesmo pedido chega duas vezes (PreToolUse e PermissionRequest): conta da primeira', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        $this->travel(2)->minutes();
        ($this->event)(['status' => 'needs_input', 'hook_event' => 'PreToolUse']);

        ($this->later)(3);

        expect(assistantNotices())->toHaveCount(1);
    });

    it('conferência que rodar antes da hora (fila adiantada): nada', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        $this->travel(4)->minutes();

        app()->call([Queue::pushed(CheckDirectWait::class)->first(), 'handle']);

        expect(assistantNotices())->toBe([]);
    });

    it('depois do lembrete, a próxima espera avisa na hora (a conversa direta acabou)', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        ($this->later)();
        ($this->works)();

        ($this->waits)();

        expect(assistantNotices())->toHaveCount(2);
    });

    it('avisos de limite de conta: guardados, saem junto do lembrete', function () {
        ($this->prompt)('roda os testes');
        NotifyAssistant::dispatch($this->session->id, 'limit', null, 'O projeto Loja passou para a conta pessoal.');
        NotifyAssistant::dispatch($this->session->id, 'context', null, 'A conversa do projeto Loja está grande.');
        expect(assistantNotices())->toBe([]);

        ($this->waits)();
        ($this->later)();

        expect(assistantNotices())->toHaveCount(1)
            ->and(assistantNotices()[0])->toContain('passou para a conta pessoal')->toContain('está grande')->toContain('5 min');
    });

    it('aviso guardado e o chat só terminou: vai ao assistente depois do prazo, como aviso normal', function () {
        ($this->prompt)('roda os testes');
        NotifyAssistant::dispatch($this->session->id, 'limit', null, 'O projeto Loja passou para a conta pessoal.');
        ($this->finishes)();

        ($this->later)();

        expect(assistantNotices())->toBe(['[Cockpit] O projeto Loja passou para a conta pessoal.']);
    });

    it('aviso guardado e o usuário respondeu: some (ele estava vendo)', function () {
        ($this->prompt)('roda os testes');
        NotifyAssistant::dispatch($this->session->id, 'limit', null, 'O projeto Loja passou para a conta pessoal.');
        ($this->waits)();
        ($this->prompt)('ok');
        ($this->finishes)();

        ($this->later)();

        expect(assistantNotices())->toBe([]);
    });

    it('tarefa do assistente concluída passa na hora', function () {
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'roda os testes', 'status' => AssistantTask::STATUS_DONE, 'reply' => 'Passou.']);
        ($this->prompt)('e o lint?');

        NotifyAssistant::dispatch($this->session->id, AgentSession::STATUS_AWAITING_REVIEW, $task->id);

        expect(assistantNotices())->toHaveCount(1)->and(assistantNotices()[0])->toContain("Tarefa #{$task->id}");
    });
});

describe('quem está conversando', function () {
    it('o assistente mandou a tarefa: avisa na hora, como antes', function () {
        ($this->prompt)('[Cockpit #3] roda os testes');
        ($this->waits)();

        expect(assistantNotices())->toHaveCount(1);
        Queue::assertNotPushed(CheckDirectWait::class);
    });

    it('a tarefa do assistente encerra a conversa direta', function () {
        ($this->prompt)('roda os testes');
        ($this->prompt)('[Cockpit #3] roda o lint');

        expect($this->session->fresh()->direct_at)->toBeNull();
    });

    it('prompt do próprio Cockpit (continue, executar plano) não muda quem conversa', function (string $server) {
        ($this->prompt)('[Cockpit #3] roda os testes');
        ($this->prompt)($server);
        expect($this->session->fresh()->direct_at)->toBeNull();

        ($this->prompt)('roda os testes');
        ($this->prompt)($server);
        expect($this->session->fresh()->direct_at)->not->toBeNull();
    })->with(['continue', Approvals::PLAN_EXECUTE_PROMPT]);

    it('sessão que o Cockpit não abriu (ex.: VS Code): sem lembrete, e o resto como antes', function () {
        $this->live = [(string) $this->assistant->id];
        ($this->prompt)('roda os testes');
        ($this->waits)();

        ($this->later)();
        expect(assistantNotices())->toBe([]);

        NotifyAssistant::dispatch($this->session->id, 'limit', null, 'O projeto Loja passou para a conta pessoal.');
        expect(assistantNotices())->toBe(['[Cockpit] O projeto Loja passou para a conta pessoal.']);
    });

    it('só o prompt conta: outro evento com texto não abre conversa direta', function () {
        ($this->event)(['status' => 'running', 'hook_event' => 'PostToolUse', 'summary' => 'roda os testes']);

        expect($this->session->fresh()->direct_at)->toBeNull();
    });

    it('o assistente conversando com o usuário não é afetado', function () {
        expect(DirectConversation::fromUser('(WhatsApp) oi'))->toBeTrue()
            ->and(DirectConversation::fromUser('[Cockpit] aviso'))->toBeFalse()
            ->and(DirectConversation::fromUser('[Cockpit #12] faça'))->toBeFalse()
            ->and(DirectConversation::fromUser(null))->toBeFalse();

        $this->withToken('secret')->postJson('/api/agent-events', [
            'project_path' => $this->assistant->project->path, 'session_id' => 'a1', 'status' => 'running', 'hook_event' => 'UserPromptSubmit', 'summary' => 'oi',
        ])->assertCreated();

        expect($this->assistant->fresh()->direct_at)->toBeNull();
    });
});

describe('o chat terminou e o usuário não respondeu', function () {
    beforeEach(fn () => Event::fake([AssistantReplied::class, DirectChatWaiting::class]));

    it('opção desligada: nada', function () {
        ($this->prompt)('roda os testes');
        ($this->finishes)();

        ($this->later)();

        Event::assertNotDispatched(AssistantReplied::class);
        Event::assertNotDispatched(DirectChatWaiting::class);
        expect(assistantNotices())->toBe([]);
    });

    it('opção ligada: frase pronta no Cockpit e nos canais, sem passar pelo assistente', function () {
        DirectConversation::setRemindFinished(true);
        ($this->prompt)('roda os testes');
        ($this->finishes)();

        ($this->later)();

        Event::assertDispatched(AssistantReplied::class, fn (AssistantReplied $e) => str_contains($e->text, 'Loja') && str_contains($e->text, '5 min') && str_starts_with((string) $e->prompt, '[Cockpit]'));
        Event::assertDispatched(DirectChatWaiting::class, fn (DirectChatWaiting $e) => $e->project->is($this->project) && str_contains($e->text, 'Loja'));
        expect(assistantNotices())->toBe([])
            ->and($this->session->fresh()->direct_at)->toBeNull();
    });

    it('viu o chat terminar (a tela marcou como visto) e não respondeu: avisa igual', function () {
        DirectConversation::setRemindFinished(true);
        ($this->prompt)('roda os testes');
        ($this->finishes)();
        $this->postJson(route('projects.seen', $this->project))->assertOk();
        expect($this->session->fresh()->status)->toBe(AgentSession::STATUS_IDLE);

        ($this->later)();

        Event::assertDispatched(DirectChatWaiting::class);
    });

    it('esperando decisão e a sessão saiu da espera sem prompt (ex.: interrompida): nada', function () {
        ($this->prompt)('roda os testes');
        ($this->waits)();
        $this->session->fresh()->update(['status' => AgentSession::STATUS_IDLE]);

        ($this->later)();

        expect(assistantNotices())->toBe([]);
    });

    it('opção ligada, respondeu e depois interrompeu (tela, sem passar pelo hook): nada', function () {
        DirectConversation::setRemindFinished(true);
        ($this->prompt)('roda os testes');
        ($this->finishes)();
        $this->travel(1)->minutes();
        ($this->prompt)('agora o lint');
        $this->session->fresh()->update(['status' => AgentSession::STATUS_IDLE]);

        ($this->later)();

        Event::assertNotDispatched(DirectChatWaiting::class);
    });

    it('opção ligada, mas ele respondeu antes: nada', function () {
        DirectConversation::setRemindFinished(true);
        ($this->prompt)('roda os testes');
        ($this->finishes)();
        ($this->prompt)('agora o lint');

        ($this->later)();

        Event::assertNotDispatched(AssistantReplied::class);
        Event::assertNotDispatched(DirectChatWaiting::class);
    });

    it('opção ligada, mas quem conversava era o assistente: nada (como hoje)', function () {
        DirectConversation::setRemindFinished(true);
        ($this->prompt)('[Cockpit #3] roda os testes');
        ($this->finishes)();

        ($this->later)();

        Event::assertNotDispatched(AssistantReplied::class);
        Event::assertNotDispatched(DirectChatWaiting::class);
    });
});

describe('pedido com botões no Telegram', function () {
    beforeEach(function () {
        $settings = app(TelegramSettings::class);
        $settings->connect('123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdef123', ['id' => 42, 'username' => 'cockpit_bot', 'first_name' => 'Cockpit']);
        $settings->pair(777, 'Sávio');
        $this->tgSent = fn () => collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/sendMessage'))->count();
    });

    it('na conversa direta não sai; sai com o lembrete', function () {
        ($this->prompt)('roda os testes');
        app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'npm test']]);
        ($this->waits)();
        expect(($this->tgSent)())->toBe(0);

        ($this->later)();

        expect(($this->tgSent)())->toBe(1);
    });

    it('respondido no chat antes dos 5 min: nunca sai', function () {
        ($this->prompt)('roda os testes');
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'npm test']]);
        ($this->waits)();
        app(Approvals::class)->answer($approval, ['decision' => 'allow']);
        ($this->works)();

        ($this->later)();

        expect(($this->tgSent)())->toBe(0);
    });

    it('pedido que já tinha saído antes da conversa direta: respondido no chat, fecha lá', function () {
        ($this->prompt)('[Cockpit #3] roda os testes');
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'npm test']]);
        ($this->prompt)('deixa que eu vejo');

        app(Approvals::class)->answer($approval, ['decision' => 'allow']);

        expect(collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/editMessageText'))->count())->toBe(1);
    });

    it('sem conversa direta: sai na hora, como antes', function () {
        ($this->prompt)('[Cockpit #3] roda os testes');
        app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'npm test']]);

        expect(($this->tgSent)())->toBe(1);
    });
});

it('Configurações: liga e desliga o aviso de chat que terminou', function () {
    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'remind_finished' => true])->assertRedirect();
    expect(DirectConversation::remindFinished())->toBeTrue()
        ->and(Setting::get(DirectConversation::REMIND_FINISHED))->toBeTrue();

    $this->put(route('settings.assistant.update'), ['name' => AssistantWorkspace::name(), 'remind_finished' => false])->assertRedirect();
    expect(DirectConversation::remindFinished())->toBeFalse();
});
