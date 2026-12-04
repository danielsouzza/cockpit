<?php

use App\Domain\Assistant\AssistantWorkspace;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// Canal WhatsApp do assistente (whatsapp/ na raiz): a pessoa escreve no chat
// consigo mesma, o bridge entrega aqui, e a resposta do assistente volta
// pro bridge, que decide se manda (só com a conversa ligada).
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.assistant.dir' => $this->dir,
        'cockpit.whatsapp.url' => 'http://whatsapp:8093',
    ]);
    Sleep::fake();
    // Cada teste troca o que o runner e o bridge respondem.
    $this->runner = fn () => Http::response(['status' => 'already_running', 'ok' => true]);
    $this->whatsapp = fn () => Http::response(['sent' => true]);
    Http::fake(fn (Request $r) => str_starts_with($r->url(), 'http://runner/') ? ($this->runner)($r) : ($this->whatsapp)($r));
});

afterEach(fn () => File::deleteDirectory($this->dir));

/**
 * Um turno do assistente: o prompt (UserPromptSubmit, que vira o summary)
 * e a resposta no Stop. O prompt diz de onde veio a pergunta.
 */
function assistantStop(string $lastMessage, ?string $path = null, ?string $prompt = '(WhatsApp) como está o Navegante?')
{
    $path ??= app(AssistantWorkspace::class)->ensure()->path;

    if ($prompt !== null) {
        test()->withToken('secret')->postJson('/api/agent-events', [
            'project_path' => $path, 'session_id' => 'conversa', 'status' => 'running', 'summary' => $prompt,
        ])->assertCreated();
    }

    return test()->withToken('secret')->postJson('/api/agent-events', [
        'project_path' => $path,
        'session_id' => 'conversa',
        'status' => 'awaiting_review',
        'last_message' => $lastMessage,
    ]);
}

/** [texto, tipo] de cada resposta repassada ao bridge. */
function whatsappReplies(): array
{
    return Http::recorded(fn (Request $r) => $r->url() === 'http://whatsapp:8093/reply')
        ->map(fn ($pair) => [$pair[0]['text'], $pair[0]['kind']])->values()->all();
}

describe('mensagem que chega do WhatsApp', function () {
    it('exige o token', function () {
        $this->postJson('/api/assistant/inbound', ['text' => 'oi'])->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('vai pro terminal do assistente como o chat digitado', function () {
        $this->withToken('secret')->postJson('/api/assistant/inbound', ['text' => ' como está o Navegante? '])->assertOk();

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/input" && $r['data'] === '(WhatsApp) como está o Navegante?');
    });

    it('texto vazio: 422, nada digitado', function () {
        $this->withToken('secret')->postJson('/api/assistant/inbound', ['text' => '   '])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('assistente fora do ar: 502 (o bridge avisa no WhatsApp)', function () {
        $this->runner = fn () => Http::response('', 500);

        $this->withToken('secret')->postJson('/api/assistant/inbound', ['text' => 'oi'])->assertStatus(502);
    });
});

describe('nota de voz que chega do WhatsApp', function () {
    beforeEach(function () {
        $this->runner = fn (Request $r) => str_contains($r->url(), '/transcribe')
            ? Http::response(['text' => ' abre o terminal do Navegante '])
            : Http::response(['status' => 'already_running', 'ok' => true]);
        $this->audio = fn (string $body = 'OggS-audio', string $type = 'audio/ogg; codecs=opus') => $this->call(
            'POST', '/api/assistant/inbound-audio', [], [], [],
            ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer secret'], $body,
        );
    });

    it('transcreve pelo runner com a sessão do assistente e digita com a marca de áudio', function () {
        ($this->audio)()->assertOk()->assertExactJson(['text' => 'abre o terminal do Navegante']);

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/transcribe?session={$assistant->id}&language=pt"
            && $r->body() === 'OggS-audio' && $r->hasHeader('Content-Type', 'audio/ogg') && $r->hasHeader('Authorization', 'Bearer secret'));
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/input"
            && $r['data'] === '(WhatsApp, áudio transcrito) abre o terminal do Navegante');
    });

    it('exige o token', function () {
        $this->call('POST', '/api/assistant/inbound-audio', [], [], [], ['CONTENT_TYPE' => 'audio/ogg'], 'x')->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('recusa o que não é nota de voz, vazio e grande demais, sem chamar o runner', function () {
        ($this->audio)('x', 'audio/mpeg')->assertStatus(415);
        ($this->audio)('')->assertUnprocessable();
        ($this->audio)(str_repeat('a', 5 * 1024 * 1024 + 1))->assertStatus(413);
        Http::assertNothingSent();
    });

    it('nada entendido: 422 e nada digitado', function () {
        $this->runner = fn () => Http::response(['text' => '  ']);

        ($this->audio)()->assertUnprocessable()->assertJson(['message' => 'Não entendi o áudio.']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/input'));
    });

    it('runner recusando: a causa dele chega no WhatsApp', function () {
        $this->runner = fn () => Http::response(['message' => 'Sem login do Claude válido pra transcrever.'], 503);

        ($this->audio)()->assertStatus(502)->assertJson(['message' => 'Sem login do Claude válido pra transcrever.']);
    });

    it('runner sem a rota de transcrição (versão antiga, 404 sem mensagem): a causa chega no WhatsApp', function () {
        $this->runner = fn () => Http::response('', 404);

        ($this->audio)()->assertStatus(502)
            ->assertJson(['message' => 'O agent-runner não transcreveu (HTTP 404). Se ele é de uma versão antiga, reinicie: docker compose up -d --renew-anon-volumes agent-runner.']);
    });

    it('runner fora do ar: 502', function () {
        $this->runner = fn () => Http::failedConnection();

        ($this->audio)()->assertStatus(502);
    });
});

describe('resposta do assistente', function () {
    it('pergunta que veio do WhatsApp: a resposta vai pro bridge, com o token', function () {
        assistantStop('Pronto, o Navegante passou nos testes.')->assertCreated();

        expect(whatsappReplies())->toBe([['Pronto, o Navegante passou nos testes.', 'reply']]);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/reply' && $r->hasHeader('Authorization', 'Bearer secret'));
    });

    it('nota de voz que veio do WhatsApp: a resposta também vai', function () {
        assistantStop('Abri.', prompt: '(WhatsApp, áudio transcrito) abre o terminal')->assertCreated();

        expect(whatsappReplies())->toBe([['Abri.', 'reply']]);
    });

    it('aviso de projeto: vai como aviso', function () {
        assistantStop('O Navegante terminou os testes.', prompt: '[Cockpit] O projeto Navegante terminou.')->assertCreated();

        expect(whatsappReplies())->toBe([['O Navegante terminou os testes.', 'notice']]);
    });

    it('pergunta digitada no chat do Cockpit: a resposta fica no Cockpit', function () {
        assistantStop('Está tudo verde.', prompt: 'como está o Navegante?')->assertCreated();

        expect(whatsappReplies())->toBe([]);
    });

    it('resposta de outro projeto não vai', function () {
        Project::create(['name' => 'Navegante', 'slug' => 'navegante', 'path' => '/tmp/navegante']);

        assistantStop('Corrigi o login.', '/tmp/navegante')->assertCreated();

        expect(whatsappReplies())->toBe([]);
    });

    it('turno sem resposta (só mudança de status) não vai', function () {
        $this->withToken('secret')->postJson('/api/agent-events', [
            'project_path' => app(AssistantWorkspace::class)->ensure()->path,
            'session_id' => 'conversa',
            'status' => 'running',
        ])->assertCreated();

        expect(whatsappReplies())->toBe([]);
    });

    it('sem o canal configurado, não chama nada', function () {
        config(['cockpit.whatsapp.url' => null]);

        assistantStop('Pronto.')->assertCreated();

        Http::assertNothingSent();
    });

    it('bridge fora do ar não derruba o hook', function () {
        $this->whatsapp = fn () => Http::failedConnection();

        assistantStop('Pronto.')->assertCreated();
    });
});

describe('painel do WhatsApp no dock', function () {
    it('mostra o status do bridge', function () {
        $this->whatsapp = fn () => Http::response(['state' => 'connected', 'qr' => null, 'number' => '5511999990000', 'active' => true]);

        $this->getJson('/assistant/whatsapp')->assertOk()->assertJson(['state' => 'connected', 'number' => '5511999990000', 'active' => true]);
    });

    it('bridge fora do ar: indisponível', function () {
        $this->whatsapp = fn () => Http::failedConnection();

        $this->getJson('/assistant/whatsapp')->assertOk()->assertExactJson(['state' => 'unavailable']);
    });

    it('sem o canal configurado: indisponível, e os comandos não chamam nada', function () {
        config(['cockpit.whatsapp.url' => null]);

        $this->getJson('/assistant/whatsapp')->assertOk()->assertExactJson(['state' => 'unavailable']);
        $this->postJson('/assistant/whatsapp/connect')->assertStatus(502);
        Http::assertNothingSent();
    });

    it('bridge recusando (token trocado): indisponível, sem vazar a resposta dele', function () {
        $this->whatsapp = fn () => Http::response(['message' => 'Unauthorized'], 401);

        $this->getJson('/assistant/whatsapp')->assertOk()->assertExactJson(['state' => 'unavailable']);
    });

    it('conectar, desconectar e ligar a conversa repassam pro bridge', function () {
        $this->postJson('/assistant/whatsapp/connect')->assertOk();
        $this->postJson('/assistant/whatsapp/logout')->assertOk();
        $this->postJson('/assistant/whatsapp/conversation', ['active' => true])->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/connect' && $r->method() === 'POST');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/logout');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/conversation' && $r['active'] === true);
    });

    it('ligar e desligar os avisos repassa pro bridge', function () {
        $this->postJson('/assistant/whatsapp/notices', ['on' => false])->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/notices' && $r['on'] === false);
    });

    it('avisos exigem true ou false', function () {
        $this->postJson('/assistant/whatsapp/notices', ['on' => 'não'])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('ligar a conversa exige true ou false', function () {
        $this->postJson('/assistant/whatsapp/conversation', ['active' => 'sim'])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('bridge fora do ar no comando: 502', function () {
        $this->whatsapp = fn () => Http::failedConnection();

        $this->postJson('/assistant/whatsapp/connect')->assertStatus(502);
    });

    it('bridge recusando o comando (token trocado): 502', function () {
        $this->whatsapp = fn () => Http::response(['message' => 'Unauthorized'], 401);

        $this->postJson('/assistant/whatsapp/connect')->assertStatus(502);
    });
});

describe('o assistente liga e desliga o WhatsApp (MCP)', function () {
    it('exige o token', function () {
        $this->postJson('/api/assistant/channels/whatsapp', ['notices' => false])->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('desliga a conversa e os avisos e devolve o status', function () {
        $this->whatsapp = fn (Request $r) => str_ends_with($r->url(), '/status')
            ? Http::response(['state' => 'connected', 'active' => false, 'notices' => false])
            : Http::response(['ok' => true]);

        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', ['conversation' => false, 'notices' => false])
            ->assertOk()->assertJson(['channel' => 'whatsapp', 'connected' => true, 'conversation' => false, 'notices' => false]);

        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/conversation' && $r['active'] === false);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/notices' && $r['on'] === false);
    });

    it('só os avisos: a conversa não é tocada', function () {
        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', ['notices' => true])->assertOk();

        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/notices' && $r['on'] === true);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/conversation'));
    });

    it('sem nada pra mudar, ou valor que não é true/false: 422', function () {
        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', [])->assertUnprocessable();
        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', ['conversation' => 'sim'])->assertUnprocessable();
        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', ['conversation' => true, 'notices' => 'não'])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('bridge fora do ar: 502', function () {
        $this->whatsapp = fn () => Http::failedConnection();

        $this->withToken('secret')->postJson('/api/assistant/channels/whatsapp', ['notices' => false])->assertStatus(502);
    });
});

describe('o assistente procura contatos e manda mensagem pra outra pessoa (MCP)', function () {
    it('exige o token', function () {
        $this->getJson('/api/assistant/whatsapp/contacts?q=jose')->assertUnauthorized();
        $this->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => 'oi'])->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('procura contatos no bridge', function () {
        $this->whatsapp = fn () => Http::response(['contacts' => [['name' => 'José', 'number' => '559391174309', 'jid' => '559391174309@s.whatsapp.net']]]);

        $this->withToken('secret')->getJson('/api/assistant/whatsapp/contacts?q=josé')
            ->assertOk()->assertJsonPath('contacts.0.name', 'José');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/contacts?q=jos%C3%A9' && $r->method() === 'GET');
    });

    it('manda pelo bridge e devolve o que ele respondeu', function () {
        $this->whatsapp = fn () => Http::response(['sent' => true, 'jid' => '559391174309@s.whatsapp.net', 'number' => '559391174309', 'name' => null]);

        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => 'Oi, tudo bem?'])
            ->assertOk()->assertJson(['sent' => true, 'number' => '559391174309']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/send' && $r['to'] === '+55 93 9117-4309' && $r['text'] === 'Oi, tudo bem?');
    });

    it('sem destinatário ou sem texto: 422, nada enviado', function () {
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['text' => 'oi'])->assertUnprocessable();
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => ''])->assertUnprocessable();
        Http::assertNothingSent();
    });

    it('bridge recusou (número fora do WhatsApp): 422 com a causa', function () {
        $this->whatsapp = fn () => Http::response(['sent' => false, 'error' => 'Esse número não está no WhatsApp: +55 93 9117-4309.']);

        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => 'oi'])
            ->assertUnprocessable()->assertJson(['message' => 'Esse número não está no WhatsApp: +55 93 9117-4309.']);
    });

    it('bridge recusando (token trocado): 502, sem passar a resposta dele adiante', function () {
        $this->whatsapp = fn () => Http::response(['message' => 'Unauthorized', 'contacts' => [['name' => 'x']], 'sent' => true], 401);

        $this->withToken('secret')->getJson('/api/assistant/whatsapp/contacts?q=x')->assertStatus(502);
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => 'oi'])->assertStatus(502);
    });

    it('bridge fora do ar: 502', function () {
        $this->whatsapp = fn () => Http::failedConnection();

        $this->withToken('secret')->getJson('/api/assistant/whatsapp/contacts?q=x')->assertStatus(502);
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => '+55 93 9117-4309', 'text' => 'oi'])->assertStatus(502);
    });
});
