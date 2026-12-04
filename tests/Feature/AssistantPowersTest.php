<?php

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Projects\Services\PullRequestService;
use App\Domain\Projects\Setup\SetupTools;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// O orquestrador (MCP `projects`) falando com a API do Cockpit pelo token
// dos hooks: ver a tela, teclar, reiniciar, containers, PR e contas.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->live = [];
    $this->inputCalls = 0;
    $this->failInputs = 0; // as N primeiras escritas no terminal caem no vazio
    $this->settings = fn ($request) => Http::response(['mode' => 'auto', 'modeLabel' => 'Auto', 'model' => 'opus', 'effort' => 'high', 'thinking' => true, 'fast' => false, 'busy' => false, 'models' => []]);
    Http::fake(function ($request) {
        $url = $request->url();

        return match (true) {
            str_ends_with($url, '/sessions') => Http::response(['live' => $this->live]),
            str_ends_with($url, '/screen') => Http::response(['live' => true, 'screen' => "Do you trust the files in this folder?\n❯ 1. Yes"]),
            str_ends_with($url, '/keys') => Http::response(['ok' => true]),
            str_ends_with($url, '/settings') => ($this->settings)($request),
            str_ends_with($url, '/input') => Http::response(['ok' => ++$this->inputCalls > $this->failInputs]),
            str_contains($url, '/accounts/') => Http::response(['logged_in' => true]),
            default => Http::response(['status' => 'spawned']),
        };
    });
    $this->project = Project::create(['name' => 'TechRios', 'slug' => 'techrios', 'path' => '/tmp/techrios-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $this->live = [(string) $this->session->id];
});

function assistantApi($test, string $method, string $uri, array $data = [])
{
    return $test->withToken('secret')->json($method, "/api/assistant/projects/{$test->project->id}{$uri}", $data);
}

function pendingApproval($test)
{
    return app(Approvals::class)->create($test->project, 'permission', 'Bash', ['tool_input' => ['command' => 'rm -rf x']]);
}

it('vê a tela do terminal, o status e os pedidos pendentes do projeto', function () {
    pendingApproval($this);

    assistantApi($this, 'GET', '/screen')->assertOk()
        ->assertJsonPath('screen', "Do you trust the files in this folder?\n❯ 1. Yes")
        ->assertJsonPath('status', AgentSession::STATUS_IDLE)
        ->assertJsonPath('pending_approvals.0.tool_name', 'Bash');
});

it('tecla no terminal do projeto', function () {
    assistantApi($this, 'POST', '/keys', ['keys' => ['down', 'enter']])->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/keys") && $r['keys'] === ['down', 'enter']);
});

it('não tecla quando há pedido esperando o usuário: essa decisão é dele, no modal', function () {
    pendingApproval($this);

    assistantApi($this, 'POST', '/keys', ['keys' => ['enter']])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Cockpit'));

    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/keys'));
});

it('recusa tecla desconhecida', function () {
    assistantApi($this, 'POST', '/keys', ['keys' => ['rm -rf']])->assertStatus(422);
});

it('reinicia o terminal do projeto continuando a conversa', function () {
    assistantApi($this, 'POST', '/restart')->assertOk();

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/spawn") && $r['restart'] === true);
});

it('sobe, para, recria e lê logs dos containers do projeto', function () {
    $tools = $this->mock(SetupTools::class);
    $tools->shouldReceive('up')->once()->andReturn(['ok' => true]);
    $tools->shouldReceive('stop')->once()->andReturn(['ok' => true]);
    $tools->shouldReceive('recreate')->once()->andReturn(['ok' => true]);
    $tools->shouldReceive('logs')->once()->with(Mockery::type(Project::class), null, 80)->andReturn('log aqui');

    assistantApi($this, 'POST', '/containers/up')->assertOk();
    assistantApi($this, 'POST', '/containers/stop')->assertOk();
    assistantApi($this, 'POST', '/containers/recreate')->assertOk();
    assistantApi($this, 'GET', '/logs?tail=80')->assertOk()->assertJsonPath('logs', 'log aqui');
    assistantApi($this, 'POST', '/containers/destroy')->assertStatus(404);
});

it('abre PR da branch atual do projeto', function () {
    $pr = $this->mock(PullRequestService::class);
    $pr->shouldReceive('uncommitted')->andReturn(0);
    $pr->shouldReceive('context')->andReturn(['defaultBase' => 'main']);
    $pr->shouldReceive('create')->once()->with(Mockery::type(Project::class), 'Corrige login', 'detalhes', 'main', [], false)
        ->andReturn(['number' => 12, 'url' => 'https://github.com/x/y/pull/12', 'reviewersError' => null]);

    assistantApi($this, 'POST', '/pull-request', ['title' => 'Corrige login', 'body' => 'detalhes'])->assertOk()
        ->assertJsonPath('url', 'https://github.com/x/y/pull/12');
});

it('troca a conta do Claude e a do GitHub do projeto pelo nome', function () {
    $aguia = ClaudeAccount::create(['slug' => 'aguia', 'name' => 'Águia']);
    $gh = Integration::create(['driver' => 'github', 'name' => 'Work', 'credentials' => 'tok', 'external_user_id' => 'work-login']);
    $this->live = [];

    assistantApi($this, 'POST', '/claude-account', ['account' => 'águia'])->assertOk();
    assistantApi($this, 'POST', '/github-account', ['account' => 'work-login'])->assertOk();
    assistantApi($this, 'POST', '/claude-account', ['account' => 'nao-existe'])->assertStatus(422);

    expect($this->project->fresh())->claude_account_id->toBe($aguia->id)->github_integration_id->toBe($gh->id);
});

it('lista os projetos com contas e pedidos pendentes', function () {
    pendingApproval($this);

    $this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()
        ->assertJsonPath('projects.0.pending_approvals', 1)
        ->assertJsonPath('projects.0.claude_account', 'Conta atual');
});

it('instrução para projeto com pedido pendente não é digitada por cima', function () {
    pendingApproval($this);

    assistantApi($this, 'POST', '/instructions', ['text' => 'faça X'])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'Cockpit'));

    expect(AssistantTask::count())->toBe(0);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/input'));
});

it('terminal que morreu entre o spawn e a digitação é reaberto e recebe a instrução', function () {
    $this->failInputs = 2; // 1ª tentativa (texto + Enter) cai no vazio

    assistantApi($this, 'POST', '/instructions', ['text' => 'faça X'])->assertOk();

    expect(Http::recorded(fn ($r) => str_ends_with($r->url(), '/spawn')))->toHaveCount(2);
});

it('aviso de projeto esperando o usuário fala do modal, não de abrir o terminal', function () {
    $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);

    $text = NotifyAssistant::message($this->session->fresh('project'), AgentSession::STATUS_NEEDS_INPUT);

    expect($text)->toContain('Cockpit')->not->toContain('abrir o terminal');
});

it('prompt antigo do orquestrador, sem edição, vira o novo (com cópia); editado pelo usuário fica', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    mkdir($dir);
    $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v1.md')));
    file_put_contents("{$dir}/CLAUDE.md", $old);
    $workspace = app(AssistantWorkspace::class);

    $workspace->writePersonaIn($dir);
    $first = file_get_contents("{$dir}/CLAUDE.md");
    $workspace->writePersonaIn($dir);
    file_put_contents("{$dir}/CLAUDE.md", $old.'minha regra');
    $workspace->writePersonaIn($dir);

    expect($first)->toContain('ver_terminal')->not->toContain('abrir o terminal daquele projeto')
        ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old)
        ->and(file_get_contents("{$dir}/CLAUDE.md"))->toBe($old.'minha regra');
});

describe('sessão do projeto (ferramenta sessao)', function () {
    it('mostra modo, modelo e esforço', function () {
        assistantApi($this, 'GET', '/settings')->assertOk()->assertJson(['mode' => 'auto', 'model' => 'opus', 'effort' => 'high']);

        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->url() === "http://runner/sessions/{$this->session->id}/settings");
    });

    it('terminal fechado: 409 ao ver', function () {
        $this->settings = fn () => Http::response(['message' => 'Sessão sem chat aberto.'], 404);

        assistantApi($this, 'GET', '/settings')->assertStatus(409);
    });

    it('muda só o que veio, com os tipos certos', function () {
        assistantApi($this, 'POST', '/settings', ['mode' => 'auto', 'effort' => 'high', 'thinking' => false])->assertOk()->assertJson(['mode' => 'auto']);

        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), "/sessions/{$this->session->id}/settings")
            && $r->data() === ['mode' => 'auto', 'effort' => 'high', 'thinking' => false]);
    });

    it('nada pra mudar ou tipo errado: 422 sem chamar o runner', function () {
        assistantApi($this, 'POST', '/settings')->assertUnprocessable();
        assistantApi($this, 'POST', '/settings', ['thinking' => 'sim'])->assertUnprocessable();

        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/settings'));
    });

    it('valor que a sessão não aceita: o 422 do runner chega ao assistente', function () {
        $this->settings = fn () => Http::response(['message' => 'Modo inválido: bypassPermissions.'], 422);

        assistantApi($this, 'POST', '/settings', ['mode' => 'bypassPermissions'])->assertUnprocessable()->assertJson(['message' => 'Modo inválido: bypassPermissions.']);
    });

    it('não mexe na sessão do próprio assistente', function () {
        $assistant = app(AssistantWorkspace::class)->ensure();

        $this->withToken('secret')->postJson("/api/assistant/projects/{$assistant->id}/settings", ['mode' => 'auto'])->assertNotFound();
    });
});
