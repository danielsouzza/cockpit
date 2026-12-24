<?php

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\Telegram\TelegramPoller;
use App\Domain\Assistant\Telegram\TelegramSettings;
use App\Models\Approval;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// Canal Telegram do assistente (app/Domain/Assistant/Telegram): o bot é
// ouvido por long polling (TelegramPoller), só o chat pareado conversa, a
// resposta volta pra ele e os pedidos dos agentes chegam com botões.
const TG_TOKEN = '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdef123';
const TG_CHAT = 777;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.assistant.dir' => $this->dir,
        'cockpit.telegram.api_url' => 'http://telegram.test',
    ]);
    Sleep::fake();

    // Cada teste troca o que o runner e o Telegram respondem.
    $this->runner = fn () => Http::response(['status' => 'already_running', 'ok' => true]);
    $this->telegram = [
        'getMe' => ['id' => 42, 'username' => 'cockpit_bot', 'first_name' => 'Cockpit'],
        'sendMessage' => ['message_id' => 501],
        'getUpdates' => [],
    ];
    Http::fake(function (Request $r) {
        if (str_starts_with($r->url(), 'http://runner/')) {
            return ($this->runner)($r);
        }
        if (str_starts_with($r->url(), 'http://telegram.test/file/')) {
            return Http::response('OggS-voz');
        }
        $result = $this->telegram[tgMethod($r)] ?? true;

        return $result instanceof Closure ? $result($r) : Http::response(['ok' => true, 'result' => $result]);
    });
});

afterEach(fn () => File::deleteDirectory($this->dir));

function tgMethod(Request $r): string
{
    return basename(parse_url($r->url(), PHP_URL_PATH));
}

/** @return array<int, array<string, mixed>> corpo de cada chamada ao método */
function tgCalls(string $method): array
{
    return Http::recorded(fn (Request $r) => str_starts_with($r->url(), 'http://telegram.test/bot') && tgMethod($r) === $method)
        ->map(fn ($pair) => $pair[0]->data())->values()->all();
}

function tgPaired(): void
{
    $settings = app(TelegramSettings::class);
    $settings->connect(TG_TOKEN, ['id' => 42, 'username' => 'cockpit_bot', 'first_name' => 'Cockpit']);
    $settings->pair(TG_CHAT, 'Daniel');
}

/** Entrega os updates como o Telegram entregaria ao poller. */
function tgReceive(array ...$updates): void
{
    static $id = 1000;
    $fake = test()->telegram;
    test()->telegram = [...$fake, 'getUpdates' => array_map(fn ($u) => ['update_id' => $id++, ...$u], $updates)];
    app(TelegramPoller::class)->tick();
    test()->telegram = $fake;
}

function tgText(string $text, int $chat = TG_CHAT): array
{
    return ['message' => ['message_id' => 1, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'first_name' => 'Daniel'], 'text' => $text]];
}

function tgButton(string $data, int $chat = TG_CHAT): array
{
    return ['callback_query' => ['id' => 'cb1', 'data' => $data, 'message' => ['message_id' => 501, 'chat' => ['id' => $chat]]]];
}

/** Turno do assistente: o prompt (vira o summary) e a resposta no Stop. */
function tgAssistantStop(string $lastMessage, string $prompt): void
{
    $path = app(AssistantWorkspace::class)->ensure()->path;
    test()->withToken('secret')->postJson('/api/agent-events', ['project_path' => $path, 'session_id' => 'c', 'status' => 'running', 'summary' => $prompt])->assertCreated();
    test()->withToken('secret')->postJson('/api/agent-events', ['project_path' => $path, 'session_id' => 'c', 'status' => 'awaiting_review', 'last_message' => $lastMessage])->assertCreated();
}

function assistantInputs(): array
{
    return sentTexts();
}

describe('conectar o bot', function () {
    it('valida o token pelo getMe e devolve o link de pareamento', function () {
        $this->postJson('/assistant/telegram/connect', ['token' => TG_TOKEN])->assertOk()
            ->assertJson(['state' => 'unpaired', 'bot' => ['username' => 'cockpit_bot']])
            ->assertJsonPath('link', fn ($link) => str_starts_with($link, 'https://t.me/cockpit_bot?start='));

        expect(json_encode(Setting::all()))->not->toContain(TG_TOKEN);
    });

    it('token com formato errado: 422 sem chamar o Telegram', function () {
        $this->postJson('/assistant/telegram/connect', ['token' => 'abc'])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('token recusado pelo Telegram: 422', function () {
        $this->telegram['getMe'] = fn () => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401);

        $this->postJson('/assistant/telegram/connect', ['token' => TG_TOKEN])->assertUnprocessable()->assertJson(['message' => 'O Telegram recusou esse token.']);
        $this->getJson('/assistant/telegram')->assertJson(['state' => 'unconfigured']);
    });

    it('desconectar apaga tudo', function () {
        tgPaired();

        $this->postJson('/assistant/telegram/disconnect')->assertOk()->assertJson(['state' => 'unconfigured', 'bot' => null]);
    });
});

describe('pareamento', function () {
    beforeEach(function () {
        app(TelegramSettings::class)->connect(TG_TOKEN, ['id' => 42, 'username' => 'cockpit_bot', 'first_name' => 'Cockpit']);
        $this->code = app(TelegramSettings::class)->pairCode();
    });

    it('/start com o código do link pareia o chat', function () {
        tgReceive(tgText("/start {$this->code}"));

        $this->getJson('/assistant/telegram')->assertJson(['state' => 'paired', 'chat' => ['name' => 'Daniel'], 'link' => null, 'conversation' => true]);
        expect(tgCalls('sendMessage')[0]['chat_id'])->toBe(TG_CHAT)
            ->and(tgCalls('setMyCommands'))->toHaveCount(1);
    });

    it('código errado ou sem código: ignora calado', function () {
        tgReceive(tgText('/start errado'), tgText('/start'), tgText('oi'));

        expect(app(TelegramSettings::class)->paired())->toBeFalse()
            ->and(tgCalls('sendMessage'))->toBe([])
            ->and(assistantInputs())->toBe([]);
    });

    it('depois de pareado, outro chat com o mesmo código não entra', function () {
        tgReceive(tgText("/start {$this->code}"));
        tgReceive(tgText("/start {$this->code}", 999), tgText('rm -rf', 999));

        expect(app(TelegramSettings::class)->chat()['id'])->toBe(TG_CHAT)
            ->and(collect(tgCalls('sendMessage'))->pluck('chat_id')->unique()->all())->toBe([TG_CHAT])
            ->and(assistantInputs())->toBe([]);
    });
});

describe('mensagem que chega do Telegram', function () {
    beforeEach(fn () => tgPaired());

    it('texto vai pro assistente com a marca, com "digitando…"', function () {
        tgReceive(tgText('como está o Navegante?'));

        expect(assistantInputs())->toBe(['(Telegram) como está o Navegante?'])
            ->and(tgCalls('sendChatAction')[0])->toBe(['chat_id' => TG_CHAT, 'action' => 'typing']);
    });

    it('"digitando…" recusado pelo Telegram (limite, rede) não perde a mensagem', function () {
        $this->telegram['sendChatAction'] = fn () => Http::response(['ok' => false, 'description' => 'Too Many Requests'], 429);

        tgReceive(tgText('como está o Navegante?'));

        expect(assistantInputs())->toBe(['(Telegram) como está o Navegante?']);
    });

    it('nota de voz: baixa, transcreve e entra com a marca de áudio, sem eco do que ouviu', function () {
        $this->runner = fn (Request $r) => str_contains($r->url(), '/transcribe')
            ? Http::response(['text' => ' abre o terminal '])
            : Http::response(['status' => 'already_running', 'ok' => true]);
        $this->telegram['getFile'] = ['file_path' => 'voice/file_1.oga'];

        tgReceive(['message' => ['message_id' => 2, 'chat' => ['id' => TG_CHAT], 'voice' => ['file_id' => 'F1', 'duration' => 3, 'file_size' => 9000]]]);

        Http::assertSent(fn (Request $r) => $r->url() === 'http://telegram.test/file/bot'.TG_TOKEN.'/voice/file_1.oga');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/transcribe') && $r->body() === 'OggS-voz');
        expect(assistantInputs())->toBe(['(Telegram, áudio transcrito) abre o terminal'])
            ->and(tgCalls('sendMessage'))->toBe([]);
    });

    it('foto: baixa a maior versão e vai pro assistente como imagem, com a legenda', function () {
        $this->telegram['getFile'] = fn (Request $r) => Http::response(['ok' => true, 'result' => ['file_path' => "photos/{$r['file_id']}.jpg"]]);

        tgReceive(['message' => ['message_id' => 3, 'chat' => ['id' => TG_CHAT], 'caption' => 'que erro é esse?', 'photo' => [
            ['file_id' => 'pequena', 'file_size' => 900, 'width' => 90],
            ['file_id' => 'grande', 'file_size' => 90000, 'width' => 1280],
        ]]]);

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        Http::assertSent(fn (Request $r) => $r->url() === 'http://telegram.test/file/bot'.TG_TOKEN.'/photos/grande.jpg');
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/prompt"
            && $r['text'] === '(Telegram) que erro é esse?'
            && $r['attachments'] === [['kind' => 'image', 'mime' => 'image/jpeg', 'data' => base64_encode('OggS-voz')]]);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/input'));
    });

    it('imagem mandada como arquivo, sem legenda: vai com o tipo dela', function () {
        $this->telegram['getFile'] = ['file_path' => 'documents/print.png'];

        tgReceive(['message' => ['message_id' => 4, 'chat' => ['id' => TG_CHAT], 'document' => ['file_id' => 'D1', 'mime_type' => 'image/png', 'file_size' => 2000]]]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/prompt')
            && $r['text'] === '(Telegram) (imagem, sem legenda)' && $r['attachments'][0]['mime'] === 'image/png');
    });

    it('imagem grande demais ou arquivo que não é imagem: avisa, nada pro assistente', function () {
        tgReceive(
            ['message' => ['message_id' => 5, 'chat' => ['id' => TG_CHAT], 'photo' => [['file_id' => 'P', 'file_size' => 6 * 1024 * 1024]]]],
            ['message' => ['message_id' => 6, 'chat' => ['id' => TG_CHAT], 'document' => ['file_id' => 'Z', 'mime_type' => 'application/zip']]],
        );

        expect(collect(tgCalls('sendMessage'))->pluck('text')->all())->toBe(['Imagem grande demais (até 5 MB).', 'Por enquanto, só texto, áudio e imagem.']);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/prompt'));
    });

    it('/parar desliga a conversa: o que vier depois não vai pro assistente; /voltar religa', function () {
        tgReceive(tgText('/parar'), tgText('oi'));
        expect(assistantInputs())->toBe([])
            ->and(tgCalls('sendMessage')[1]['text'])->toContain('Conversa desligada');

        tgReceive(tgText('/voltar'), tgText('oi'));
        expect(assistantInputs())->toBe(['(Telegram) oi']);
    });

    it('assistente fora do ar: avisa no chat', function () {
        $this->runner = fn () => Http::response('', 500);

        tgReceive(tgText('oi'));

        expect(collect(tgCalls('sendMessage'))->pluck('text')->last())->toContain('agent-runner fora do ar');
    });
});

describe('resposta do assistente', function () {
    beforeEach(fn () => tgPaired());

    it('pergunta que veio do Telegram: a resposta volta pro chat pareado', function () {
        tgAssistantStop('O Navegante passou nos testes.', '(Telegram) como está o Navegante?');

        expect(tgCalls('sendMessage'))->toBe([['chat_id' => TG_CHAT, 'text' => 'O Navegante passou nos testes.', 'link_preview_options' => ['is_disabled' => true]]]);
    });

    it('pergunta que veio do WhatsApp ou do Cockpit: nada no Telegram', function () {
        tgAssistantStop('Pronto.', '(WhatsApp) e aí?');
        tgAssistantStop('Pronto.', 'digitado no Cockpit');

        expect(tgCalls('sendMessage'))->toBe([]);
    });

    it('aviso de projeto vai; com os avisos desligados, não', function () {
        tgAssistantStop('O Navegante terminou.', '[Cockpit] O projeto Navegante terminou.');
        app(TelegramSettings::class)->setNotices(false);
        tgAssistantStop('O Mentor terminou.', '[Cockpit] O projeto Mentor terminou.');

        expect(collect(tgCalls('sendMessage'))->pluck('text')->all())->toBe(['O Navegante terminou.']);
    });

    it('resposta longa vai em mais de uma mensagem', function () {
        tgAssistantStop(str_repeat("linha\n", 1000), '(Telegram) lista tudo');

        expect(tgCalls('sendMessage'))->toHaveCount(2);
    });

    it('Telegram fora do ar não derruba o hook', function () {
        $this->telegram['sendMessage'] = fn () => Http::failedConnection();

        tgAssistantStop('Pronto.', '(Telegram) oi');
    });
});

describe('pedidos dos agentes com botões', function () {
    beforeEach(function () {
        tgPaired();
        $this->project = Project::create(['name' => 'Navegante', 'slug' => 'navegante', 'path' => '/tmp/navegante']);
    });

    it('permissão chega com Permitir, Negar e a sugestão do Claude', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', [
            'tool_input' => ['command' => 'npm test', 'description' => 'Roda os testes'],
            'permission_suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'npm test:*']]]],
        ]);

        $sent = tgCalls('sendMessage')[0];
        expect($sent['text'])->toContain('Navegante pede permissão: Bash')->toContain('$ npm test')
            ->and($sent['reply_markup']['inline_keyboard'])->toBe([
                [['text' => '✅ Permitir', 'callback_data' => "ap:{$approval->id}:allow"], ['text' => '❌ Negar', 'callback_data' => "ap:{$approval->id}:deny"]],
                [['text' => '♾ Sempre: Bash(npm test:*)', 'callback_data' => "ap:{$approval->id}:always:0"]],
            ]);
    });

    it('apertar Permitir aprova o pedido e a mensagem perde os botões', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        tgReceive(tgButton("ap:{$approval->id}:allow"));

        expect($approval->fresh()->status)->toBe(Approval::ANSWERED)
            ->and($approval->fresh()->hook_output['hookSpecificOutput']['decision']['behavior'])->toBe('allow')
            ->and(tgCalls('answerCallbackQuery')[0]['text'])->toBe('Feito.')
            ->and(tgCalls('editMessageText')[0])->toMatchArray(['message_id' => 501, 'reply_markup' => ['inline_keyboard' => []]])
            ->and(tgCalls('editMessageText')[0]['text'])->toEndWith('✅ Permitido');
    });

    it('"sempre" leva a regra sugerida', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', [
            'tool_input' => ['command' => 'npm test'],
            'permission_suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'npm test:*']]]],
        ]);

        tgReceive(tgButton("ap:{$approval->id}:always:0"));

        expect($approval->fresh()->hook_output['hookSpecificOutput']['decision']['updatedPermissions'][0]['rules'][0]['ruleContent'])->toBe('npm test:*');
    });

    it('respondido no Cockpit: a mensagem do Telegram fecha com o desfecho', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        app(Approvals::class)->answer($approval, ['decision' => 'deny']);

        expect(tgCalls('editMessageText')[0]['text'])->toEndWith('❌ Negado');
    });

    it('botão de pedido já resolvido: avisa, sem mudar nada', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        app(Approvals::class)->answer($approval, ['decision' => 'deny']);

        tgReceive(tgButton("ap:{$approval->id}:allow"));

        expect(tgCalls('answerCallbackQuery')[0]['text'])->toBe('Esse pedido já foi resolvido.')
            ->and($approval->fresh()->hook_output['hookSpecificOutput']['decision']['behavior'])->toBe('deny');
    });

    it('botão vindo de outro chat não responde nada', function () {
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        tgReceive(tgButton("ap:{$approval->id}:allow", 999));

        expect($approval->fresh()->status)->toBe(Approval::PENDING);
    });

    it('pergunta de escolha única: um botão por opção, e a opção vira a resposta', function () {
        $question = ['question' => 'Qual banco?', 'header' => 'Banco', 'multiSelect' => false, 'options' => [['label' => 'Postgres'], ['label' => 'MySQL']]];
        $approval = app(Approvals::class)->create($this->project, 'question', 'AskUserQuestion', ['tool_input' => ['questions' => [$question]]]);

        expect(tgCalls('sendMessage')[0]['reply_markup']['inline_keyboard'])->toBe([
            [['text' => 'Postgres', 'callback_data' => "ap:{$approval->id}:opt:0"]],
            [['text' => 'MySQL', 'callback_data' => "ap:{$approval->id}:opt:1"]],
        ]);

        tgReceive(tgButton("ap:{$approval->id}:opt:1"));

        expect($approval->fresh()->hook_output['hookSpecificOutput']['updatedInput']['answers'])->toBe(['Qual banco?' => 'MySQL'])
            ->and(tgCalls('editMessageText')[0]['text'])->toEndWith('✅ Respondido: MySQL');
    });

    it('várias perguntas: sem botões, responde no Cockpit', function () {
        $q = fn ($t) => ['question' => $t, 'multiSelect' => false, 'options' => [['label' => 'Sim'], ['label' => 'Não']]];
        app(Approvals::class)->create($this->project, 'question', 'AskUserQuestion', ['tool_input' => ['questions' => [$q('A?'), $q('B?')]]]);

        expect(tgCalls('sendMessage')[0])->not->toHaveKey('reply_markup')
            ->and(tgCalls('sendMessage')[0]['text'])->toEndWith('Responda no Cockpit.');
    });

    it('plano: aprovar pelo botão', function () {
        $approval = app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => '1. Fazer X']]);

        tgReceive(tgButton("ap:{$approval->id}:allow"));

        // Plano aprovado: o ExitPlanMode volta negado com o motivo e o Cockpit
        // executa no fim do turno, no modo auto (Approvals::PLAN_APPROVED_REASON).
        expect($approval->fresh()->hook_output['hookSpecificOutput']['permissionDecisionReason'])->toBe(Approvals::PLAN_APPROVED_REASON)
            ->and(tgCalls('editMessageText')[0]['text'])->toEndWith('✅ Plano aprovado');
    });

    it('com os avisos desligados, os pedidos não chegam', function () {
        app(TelegramSettings::class)->setNotices(false);

        app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        expect(tgCalls('sendMessage'))->toBe([]);
    });
});

describe('poller', function () {
    it('sem bot configurado, só espera', function () {
        expect(app(TelegramPoller::class)->tick())->toBe(0);
        Http::assertNothingSent();
    });

    it('tira o webhook uma vez, avança o offset e marca que está vivo', function () {
        tgPaired();
        $poller = app(TelegramPoller::class);

        $this->telegram['getUpdates'] = [['update_id' => 50, ...tgText('/start')], ['update_id' => 51, ...tgText('/start')]];
        expect($poller->tick())->toBe(2);
        $this->telegram['getUpdates'] = [];
        $poller->tick();

        expect(tgCalls('deleteWebhook'))->toHaveCount(1)
            ->and(tgCalls('getUpdates')[1]['offset'])->toBe(52)
            ->and(TelegramPoller::alive())->toBeTrue();
    });

    it('Telegram fora do ar: espera e tenta de novo, sem derrubar o laço', function () {
        tgPaired();
        $this->telegram['getUpdates'] = fn () => Http::failedConnection();

        expect(app(TelegramPoller::class)->tick())->toBe(0);
        Sleep::assertSleptTimes(1);
    });
});

describe('o assistente liga e desliga o Telegram (MCP)', function () {
    it('sem pareamento: 502', function () {
        $this->withToken('secret')->postJson('/api/assistant/channels/telegram', ['notices' => false])->assertStatus(502);
    });

    it('pareado: muda e devolve o que ficou', function () {
        tgPaired();

        $this->withToken('secret')->postJson('/api/assistant/channels/telegram', ['notices' => false])->assertOk()
            ->assertExactJson(['channel' => 'telegram', 'label' => 'Telegram', 'connected' => true, 'conversation' => true, 'notices' => false]);
    });

    it('canal desconhecido: 404', function () {
        $this->withToken('secret')->postJson('/api/assistant/channels/sms', ['notices' => false])->assertNotFound();
    });
});

describe('tópicos privados dos projetos', function () {
    beforeEach(function () {
        tgPaired();
        $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja']);
        $this->telegram['createForumTopic'] = ['message_thread_id' => 73];
        $this->postJson('/assistant/telegram/topics', ['enabled' => true, 'auto' => true, 'selected' => [$this->project->id]])->assertOk();
    });

    it('reserva a criação de tópicos ao bot e mantém o Geral no assistente', function () {
        $this->telegram['getMe'] += ['has_topics_enabled' => true, 'allows_users_to_create_topics' => true];
        tgReceive(tgText('oi'));
        tgReceive(tgText('voltei'));
        expect(tgCalls('setMySettings'))->toBe([[
            'has_topics_enabled' => true,
            'has_topic_sidebar' => true,
            'allows_users_to_create_topics' => false,
        ]])->and(tgCalls('createForumTopic'))->toHaveCount(1)
            ->and(assistantInputs())->toBe(['(Telegram) oi', '(Telegram) voltei']);
    });

    it('reutiliza a sessão web e devolve a resposta só no tópico', function () {
        $session = $this->project->agentSessions()->create(['status' => 'idle']);
        $update = tgText('corrigir');
        $update['message']['message_thread_id'] = 73;
        tgReceive($update);
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$session->id}/prompt" && $r['text'] === '(Telegram) corrigir');
        expect(tgCalls('createForumTopic'))->toBe([['chat_id' => TG_CHAT, 'name' => 'Loja']]);
        $payload = ['project_path' => $this->project->path, 'session_id' => 'loja'];
        $this->withToken('secret')->postJson('/api/agent-events', $payload + ['status' => 'running', 'summary' => '(Telegram) corrigir'])->assertCreated();
        $this->withToken('secret')->postJson('/api/agent-events', $payload + ['status' => 'awaiting_review', 'last_message' => 'Feito'])->assertCreated();
        expect(tgCalls('sendMessage'))->toHaveCount(1)->and(tgCalls('sendMessage')[0])->toMatchArray(['message_thread_id' => 73, 'text' => 'Feito']);
    });

    it('não encaminha tópicos desconhecidos ou desmarcados ao assistente', function () {
        $update = tgText('oi');
        $update['message']['message_thread_id'] = 74;
        tgReceive($update);
        $this->postJson('/assistant/telegram/topics', ['enabled' => true, 'auto' => true, 'selected' => []])->assertOk();
        $update['message']['message_thread_id'] = 73;
        tgReceive($update);
        expect(assistantInputs())->toBe([])->and(array_column(tgCalls('sendMessage'), 'message_thread_id'))->toBe([74, 73]);
    });

    it('confere o projeto do tópico antes de aprovar', function () {
        tgReceive();
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'npm test']]);
        expect(tgCalls('sendMessage')[0]['message_thread_id'])->toBe(73);
        $button = tgButton("ap:{$approval->id}:allow");
        $button['callback_query']['message']['message_thread_id'] = 80;
        tgReceive($button);
        expect($approval->fresh()->status)->toBe(Approval::PENDING);
        $button['callback_query']['message']['message_thread_id'] = 73;
        tgReceive($button);
        expect($approval->fresh()->status)->toBe(Approval::ANSWERED);
    });

    it('mantém o chat principal ativo quando a criação falha e tenta novamente', function () {
        $this->telegram['createForumTopic'] = fn () => Http::response(['ok' => false, 'error_code' => 429], 429);
        tgReceive(tgText('olá'));
        expect(assistantInputs())->toContain('(Telegram) olá');
        $this->getJson('/assistant/telegram')->assertJsonPath('topics.error', fn ($error) => str_contains($error, '429'));
        $this->telegram['createForumTopic'] = ['message_thread_id' => 73];
        tgReceive();
        $this->getJson('/assistant/telegram')->assertJsonPath('topics.error', null)->assertJsonPath('topics.linked', [$this->project->id]);
    });

    it('agrupa frentes, mantém o tópico principal e envia à sessão da frente', function () {
        tgReceive();
        $front = Project::create([
            'parent_project_id' => $this->project->id, 'is_worktree' => true,
            'name' => 'Loja — Checkout', 'slug' => 'loja-checkout', 'path' => '/tmp/loja-checkout', 'branch' => 'feat/checkout',
        ]);
        $session = $front->agentSessions()->create(['status' => 'idle']);
        $this->getJson('/assistant/telegram')->assertJsonCount(1, 'topics.projects')
            ->assertJsonPath('topics.projects.0.fronts.0.label', 'Principal')
            ->assertJsonPath('topics.projects.0.fronts.1.label', 'Checkout')
            ->assertJsonPath('topics.projects.0.fronts.1.branch', 'feat/checkout');
        $this->telegram['createForumTopic'] = ['message_thread_id' => 81];
        $update = tgText('corrigir checkout');
        $update['message']['message_thread_id'] = 81;
        tgReceive($update);
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$session->id}/prompt");
        expect(array_column(tgCalls('createForumTopic'), 'name'))->toBe(['Loja', 'Loja › Checkout']);
        $this->postJson('/assistant/telegram/topics', ['enabled' => true, 'auto' => false, 'selected' => [$front->id]])
            ->assertJsonPath('topics.selected', [$front->id]);
        $this->project->update(['name' => 'Vendas']);
        tgReceive();
        expect(tgCalls('editForumTopic'))->toBe([['chat_id' => TG_CHAT, 'message_thread_id' => 81, 'name' => 'Vendas › Checkout']]);
        $front->delete();
        tgReceive();
        $this->getJson('/assistant/telegram')->assertJsonPath('topics.selected', []);
    });

    it('renomeia sem duplicar e inclui novos projetos', function () {
        tgReceive();
        $this->project->update(['name' => 'Vendas']);
        tgReceive();
        Project::create(['name' => 'Site', 'slug' => 'site', 'path' => '/tmp/site']);
        $this->telegram['createForumTopic'] = ['message_thread_id' => 81];
        tgReceive();
        tgReceive();
        expect(array_column(tgCalls('createForumTopic'), 'name'))->toBe(['Loja', 'Site'])
            ->and(tgCalls('editForumTopic'))->toBe([['chat_id' => TG_CHAT, 'message_thread_id' => 73, 'name' => 'Vendas']]);
    });
});
