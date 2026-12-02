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
    Http::fake(fn (Request $r) => str_starts_with($r->url(), 'http://runner/') ? ($this->runner)() : ($this->whatsapp)());
});

afterEach(fn () => File::deleteDirectory($this->dir));

function assistantStop(string $lastMessage, ?string $path = null)
{
    return test()->withToken('secret')->postJson('/api/agent-events', [
        'project_path' => $path ?? app(AssistantWorkspace::class)->ensure()->path,
        'session_id' => 'conversa',
        'status' => 'awaiting_review',
        'last_message' => $lastMessage,
    ]);
}

function whatsappReplies(): array
{
    return Http::recorded(fn (Request $r) => $r->url() === 'http://whatsapp:8093/reply')
        ->map(fn ($pair) => $pair[0]['text'])->all();
}

describe('mensagem que chega do WhatsApp', function () {
    it('exige o token', function () {
        $this->postJson('/api/assistant/inbound', ['text' => 'oi'])->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('vai pro terminal do assistente como o chat digitado', function () {
        $this->withToken('secret')->postJson('/api/assistant/inbound', ['text' => ' como está o Navegante? '])->assertOk();

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/input" && $r['data'] === 'como está o Navegante?');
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

describe('resposta do assistente', function () {
    it('vai pro bridge com o token', function () {
        assistantStop('Pronto, o Navegante passou nos testes.')->assertCreated();

        expect(whatsappReplies())->toBe(['Pronto, o Navegante passou nos testes.']);
        Http::assertSent(fn (Request $r) => $r->url() === 'http://whatsapp:8093/reply' && $r->hasHeader('Authorization', 'Bearer secret'));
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
