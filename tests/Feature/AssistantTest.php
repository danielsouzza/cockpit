<?php

use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantTasks;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Projects\Presenters\SpaceTree;
use App\Events\AgentSessionUpdated;
use App\Jobs\CollectOpenCodeTask;
use App\Jobs\FlushAssistantNotices;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.assistant.dir' => $this->dir,
        'cockpit.assistant.name' => 'Atlas',
    ]);
    Sleep::fake();

    $this->project = Project::create(['name' => 'Navegante', 'slug' => 'navegante', 'path' => '/tmp/navegante']);
    $this->api = fn () => $this->withToken('secret');
});

afterEach(fn () => File::deleteDirectory($this->dir));

describe('workspace', function () {
    it('monta a pasta do assistente: persona, MCP, permissões e hooks', function () {
        $project = app(AssistantWorkspace::class)->ensure();

        $settings = json_decode(file_get_contents($this->dir.'/.claude/settings.json'), true);
        $mcp = json_decode(file_get_contents($this->dir.'/.mcp.json'), true);

        expect($project->kind)->toBe(Project::KIND_ASSISTANT)
            ->and($project->path)->toBe($this->dir)
            ->and(file_get_contents($this->dir.'/CLAUDE.md'))->toContain('Você é Atlas')
            ->and($mcp['mcpServers']['projects']['args'])->toBe(['/app/src/mcp/projects.mjs'])
            ->and($settings['permissions']['allow'])->toBe(['mcp__projects'])
            ->and($settings['permissions']['deny'])->toContain('Bash', 'Edit', 'Write', 'mcp__cockpit')
            // Negar Read também impediria o Claude Code de carregar o CLAUDE.md (persona).
            ->and($settings['permissions']['deny'])->not->toContain('Read')
            ->and($settings['enableAllProjectMcpServers'])->toBeTrue()
            ->and($settings['voice'])->toBe(['enabled' => true, 'mode' => 'tap'])
            ->and($settings['language'])->toBe('portuguese')
            ->and(array_keys($settings['hooks']))->toContain('Stop', 'UserPromptSubmit');
    });

    it('mantém servidores MCP que você adicionou no .mcp.json', function () {
        File::ensureDirectoryExists($this->dir);
        file_put_contents($this->dir.'/.mcp.json', json_encode(['mcpServers' => [
            'clickup' => ['type' => 'http', 'url' => 'https://mcp.clickup.com/mcp'],
            'projects' => ['command' => 'velho'],
        ]]));

        app(AssistantWorkspace::class)->ensure();

        $mcp = json_decode(file_get_contents($this->dir.'/.mcp.json'), true)['mcpServers'];

        expect($mcp['clickup'])->toBe(['type' => 'http', 'url' => 'https://mcp.clickup.com/mcp'])
            ->and($mcp['projects']['args'])->toBe(['/app/src/mcp/projects.mjs']);
    });

    it('mantém ferramentas que você liberou, sem soltar os bloqueios', function () {
        File::ensureDirectoryExists($this->dir.'/.claude');
        file_put_contents($this->dir.'/.claude/settings.json', json_encode(['permissions' => [
            'allow' => ['mcp__clickup'],
            'deny' => [],
        ]]));

        app(AssistantWorkspace::class)->ensure();

        $permissions = json_decode(file_get_contents($this->dir.'/.claude/settings.json'), true)['permissions'];

        expect($permissions['allow'])->toBe(['mcp__projects', 'mcp__clickup'])
            ->and($permissions['deny'])->toBe(AssistantWorkspace::DENIED_TOOLS);
    });

    it('é idempotente e não apaga a persona editada', function () {
        app(AssistantWorkspace::class)->ensure();
        file_put_contents($this->dir.'/CLAUDE.md', 'minha persona');
        $settings = file_get_contents($this->dir.'/.claude/settings.json');

        app(AssistantWorkspace::class)->ensure();

        expect(Project::where('kind', Project::KIND_ASSISTANT)->count())->toBe(1)
            ->and(file_get_contents($this->dir.'/CLAUDE.md'))->toBe('minha persona')
            ->and(file_get_contents($this->dir.'/.claude/settings.json'))->toBe($settings);
    });

    it('fica fora das listas de projetos', function () {
        Http::fake(['runner/sessions' => Http::response(['live' => []])]);
        app(AssistantWorkspace::class)->ensure();

        expect(app(SpaceTree::class)->all()->pluck('name')->all())->toBe(['Navegante']);
    });
});

describe('api do MCP', function () {
    it('exige o token', function () {
        $this->getJson('/api/assistant/projects')->assertUnauthorized();
    });

    it('lista os projetos sem o assistente', function () {
        Http::fake(['runner/sessions' => Http::response(['live' => []])]);
        app(AssistantWorkspace::class)->ensure();
        AgentSession::create(['project_id' => $this->project->id, 'status' => 'awaiting_review', 'summary' => 'corrige o login']);

        ($this->api)()->getJson('/api/assistant/projects')
            ->assertOk()
            ->assertJsonCount(1, 'projects')
            ->assertJsonPath('projects.0.name', 'Navegante')
            ->assertJsonPath('projects.0.status', 'awaiting_review')
            ->assertJsonPath('projects.0.last_prompt', 'corrige o login');
    });

    it('mostra a última resposta, mas não o próprio assistente', function () {
        AgentSession::create(['project_id' => $this->project->id, 'status' => 'awaiting_review', 'last_message' => 'Pronto, corrigi.']);
        $assistant = app(AssistantWorkspace::class)->ensure();

        ($this->api)()->getJson("/api/assistant/projects/{$this->project->id}")->assertJsonPath('last_message', 'Pronto, corrigi.');
        ($this->api)()->getJson("/api/assistant/projects/{$assistant->id}")->assertNotFound();
    });

    it('abre o terminal, digita a instrução, envia e marca a sessão', function () {
        Http::fake([
            'runner/sessions/*/spawn' => Http::response(['status' => 'spawned', 'transcript_path' => '/log']),
            'runner/sessions/*/input' => Http::response(['ok' => true]),
        ]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", ['text' => 'roda os testes'])
            ->assertOk()
            ->assertJson(['ok' => true, 'queued' => false]);

        $inputs = sentTexts();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/spawn') && $r['trust_folder'] === true);
        $task = AssistantTask::sole();
        expect($inputs[0])->toStartWith("[Cockpit #{$task->id}]")
            ->toContain('subagente em segundo plano')
            ->toContain("[Cockpit #{$task->id} concluída]")
            ->toEndWith("Tarefa:\nroda os testes")
            // Chat: texto e envio numa chamada só (digitado, se misturava com outra mensagem).
            ->and($inputs)->toHaveCount(1)
            ->and($task->instruction)->toBe('roda os testes');
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 2.0);
    });

    it('guarda o próximo passo combinado', function () {
        Http::fake(['runner/*' => Http::response(['status' => 'spawned', 'ok' => true])]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", [
            'text' => 'cria o endpoint de reservas',
            'then' => 'mandar pro front consumir',
        ])->assertOk();

        expect(AssistantTask::sole()->next_step)->toBe('mandar pro front consumir');
    });

    it('avisa quando o projeto estava ocupado', function () {
        Http::fake(['runner/*' => Http::response(['status' => 'already_running', 'ok' => true])]);
        AgentSession::create(['project_id' => $this->project->id, 'status' => 'running']);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", ['text' => 'e o README'])
            ->assertJson(['queued' => true]);
    });

    it('agent-runner fora do ar vira 502', function () {
        Http::fake(['runner/*' => Http::response('', 500)]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", ['text' => 'x'])->assertStatus(502);
        expect(AssistantTask::count())->toBe(0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/opencode'));
    });

    it('recusa OpenCode explícito quando a chave não está configurada', function () {
        Http::fake(['runner/settings/opencode' => Http::response(['configured' => false])]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", [
            'text' => 'roda os testes', 'agent' => 'opencode',
        ])->assertConflict();

        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        expect(AssistantTask::count())->toBe(0);
    });

    it('envia a tarefa ao OpenCode quando ele é escolhido', function () {
        Queue::fake();
        Http::fake([
            'runner/settings/opencode' => Http::response(['configured' => true]),
            'runner/opencode/tasks' => Http::response(['message_id' => 'msg_test'], 202),
        ]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", [
            'text' => 'analisa a pasta', 'agent' => 'opencode', 'mode' => 'plan',
        ])->assertOk()->assertJson(['agent' => 'opencode', 'mode' => 'plan']);

        $task = AssistantTask::sole();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/opencode/tasks')
            && $request['directory'] === $this->project->path
            && $request['plan'] === true
            && str_contains($request['text'], $task->marker()));
        Queue::assertPushed(CollectOpenCodeTask::class, fn ($job) => $job->taskId === $task->id && $job->messageId === 'msg_test');
    });

    it('mantém a recusa por cota do Claude mesmo com OpenCode ativado', function () {
        Http::fake(['runner/settings/opencode' => Http::response(['configured' => true])]);
        $this->project->claudeAccount()->update(['limited_until' => now()->addHour()]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", [
            'text' => 'analisa a pasta',
        ])->assertConflict();

        Http::assertNothingSent();
        expect(AssistantTask::count())->toBe(0);
    });

    it('prefere Claude quando os dois agentes estão disponíveis', function () {
        Http::fake([
            'runner/settings/opencode' => Http::response(['configured' => true]),
            'runner/sessions/*/spawn' => Http::response(['status' => 'already_running']),
            'runner/sessions/*/prompt' => Http::response(['ok' => true]),
        ]);

        ($this->api)()->postJson("/api/assistant/projects/{$this->project->id}/instructions", [
            'text' => 'roda os testes',
        ])->assertOk()->assertJsonPath('agent', 'claude');

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/opencode'));
    });

    it('devolve a resposta da tarefa em partes', function () {
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'doc', 'status' => 'done', 'reply' => str_repeat('a', AssistantTasks::PART + 10)]);

        ($this->api)()->getJson("/api/assistant/tasks/{$task->id}")
            ->assertJson(['total' => AssistantTasks::PART + 10, 'next_offset' => AssistantTasks::PART]);
        ($this->api)()->getJson("/api/assistant/tasks/{$task->id}?offset=".AssistantTasks::PART)
            ->assertJson(['reply' => str_repeat('a', 10), 'next_offset' => null]);
    });
});

describe('retorno pro assistente', function () {
    beforeEach(function () {
        Queue::fake();
        $this->session = AgentSession::create(['project_id' => $this->project->id, 'claude_session_id' => 'abc', 'status' => 'running']);
        $this->event = fn (array $data) => ($this->api)()->postJson('/api/agent-events', [
            'project_path' => '/tmp/navegante',
            'session_id' => 'abc',
            ...$data,
        ]);
    });

    it('guarda a última resposta do turno', function () {
        ($this->event)(['status' => 'awaiting_review', 'last_message' => 'Corrigi o login.'])->assertCreated();

        expect($this->session->fresh()->last_message)->toBe('Corrigi o login.');
    });

    it('só a resposta com a marca da tarefa volta, uma vez', function () {
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'cria o endpoint']);

        ($this->event)(['status' => 'awaiting_review', 'last_message' => "Lancei a tarefa [Cockpit #{$task->id}] num subagente."]);
        ($this->event)(['status' => 'awaiting_review', 'last_message' => 'Pronto, mudei a cor do botão.']);
        Queue::assertNotPushed(NotifyAssistant::class);

        ($this->event)(['status' => 'awaiting_review', 'last_message' => "[Cockpit #{$task->id} concluída]\nGET /api/reservas"]);
        ($this->event)(['status' => 'awaiting_review', 'last_message' => "[Cockpit #{$task->id} concluída]\nde novo"]);

        Queue::assertPushed(NotifyAssistant::class, fn ($job) => $job->taskId === $task->id);
        Queue::assertPushed(NotifyAssistant::class, 1);
        expect($task->fresh())->status->toBe('done')->reply->toBe('GET /api/reservas');
    });

    it('aviso de tarefa: resposta curta colada, longa por get_task, e o próximo passo', function () {
        $short = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'x', 'reply' => "Criei:\n\nGET /api/reservas", 'next_step' => 'mandar pro front']);
        $long = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'x', 'reply' => str_repeat('a', NotifyAssistant::INLINE + 1)]);
        $session = $this->session->fresh('project');

        expect(NotifyAssistant::taskMessage($short, $session))
            ->toStartWith("[Cockpit] Tarefa #{$short->id}")
            ->toContain("«Criei:\n\nGET /api/reservas»")
            ->toContain('Próximo passo que você combinou com o usuário: «mandar pro front»')
            ->and(NotifyAssistant::taskMessage($long, $session))
            ->toContain("get_task({$long->id})")
            ->not->toContain('aaaa');
    });

    it('não avisa turno que o assistente não mandou', function () {
        ($this->event)(['status' => 'awaiting_review']);

        Queue::assertNotPushed(NotifyAssistant::class);
    });

    it('avisa quando começa a esperar o usuário, sem repetir', function () {
        ($this->event)(['status' => 'needs_input']);
        ($this->event)(['status' => 'needs_input']);

        Queue::assertPushed(NotifyAssistant::class, fn ($job) => $job->status === 'needs_input');
        Queue::assertPushed(NotifyAssistant::class, 1);
    });

    it('o aviso conta o projeto e o essencial da resposta', function () {
        $this->session->update(['last_message' => "Corrigi o login.\n\nTestes passando."]);

        expect(NotifyAssistant::message($this->session->fresh('project'), 'awaiting_review'))
            ->toStartWith('[Cockpit] O projeto Navegante terminou')
            ->toContain('«Corrigi o login. Testes passando.»')
            ->and(NotifyAssistant::message($this->session->fresh('project'), 'needs_input'))
            ->toContain('esperando o usuário');
    });

    it('só digita no assistente se ele estiver rodando', function () {
        $assistant = app(AssistantWorkspace::class)->session();
        $live = [];
        Http::fake([
            'runner/sessions' => function () use (&$live) {
                return Http::response(['live' => $live]);
            },
            'runner/*' => Http::response(['status' => 'already_running']),
        ]);
        // O aviso vai pro lote (FlushAssistantNotices); quem digita é o envio do lote.
        $notify = function () {
            (new NotifyAssistant($this->session->id, 'needs_input'))->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
            (new FlushAssistantNotices)->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
        };

        $notify();
        expect(sentTexts())->toBe([]);

        // A sessão do projeto também aberta no runner: o aviso de esperar o
        // usuário só vale pra sessão que o Cockpit controla.
        $live = [(string) $assistant->id, (string) $this->session->id];
        $notify();
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/input" && str_starts_with($r['data'], '[Cockpit]'));
    });

    it('só o assistente leva a última resposta no broadcast', function () {
        $assistant = app(AssistantWorkspace::class)->session();

        expect((new AgentSessionUpdated($assistant, 'Mandei pro Navegante.'))->broadcastWith())
            ->toMatchArray(['is_assistant' => true, 'last_message' => 'Mandei pro Navegante.'])
            ->and((new AgentSessionUpdated($this->session, 'segredo'))->broadcastWith())
            ->toMatchArray(['is_assistant' => false, 'last_message' => null]);
    });
});

describe('voz', function () {
    it('sem ElevenLabs, o navegador fala (204)', function () {
        $this->postJson('/assistant/speech', ['text' => 'Olá'])->assertNoContent();
    });

    it('com ElevenLabs, devolve o mp3', function () {
        Integration::create(['driver' => 'elevenlabs', 'name' => 'ElevenLabs', 'credentials' => 'sk_test']);
        Http::fake(['api.elevenlabs.io/*' => Http::response('MP3DATA', 200, ['Content-Type' => 'audio/mpeg'])]);

        $this->post('/assistant/speech', ['text' => 'Olá'])
            ->assertOk()
            ->assertHeader('Content-Type', 'audio/mpeg');

        Http::assertSent(fn (Request $r) => $r->hasHeader('xi-api-key', 'sk_test') && $r['text'] === 'Olá' && str_contains($r->url(), '/text-to-speech/'));
    });

    it('ElevenLabs falhando cai pra voz do navegador', function () {
        Integration::create(['driver' => 'elevenlabs', 'name' => 'ElevenLabs', 'credentials' => 'sk_test']);
        Http::fake(['api.elevenlabs.io/*' => Http::response('quota', 429)]);

        $this->postJson('/assistant/speech', ['text' => 'Olá'])->assertNoContent();
    });

    it('exige texto', function () {
        $this->postJson('/assistant/speech', [])->assertUnprocessable();
    });

    it('a fala do usuário vai pro terminal do assistente', function () {
        Http::fake(['runner/*' => Http::response(['status' => 'already_running', 'ok' => true])]);

        $this->postJson('/assistant/message', ['text' => ' no Navegante, roda os testes '])->assertOk();

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        expect(sentTexts())->toBe(['no Navegante, roda os testes']);
    });

    it('start entrega o chat do assistente', function () {
        config(['cockpit.agent_runner_ws_url' => 'ws://runner-ws']);
        Http::fake(['runner/*' => Http::response(['status' => 'already_running', 'ok' => true])]);

        $response = $this->postJson('/assistant/start')->assertOk();

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        expect($response->json('ws_url'))->toBe("ws://runner-ws/ws/chat/{$assistant->id}?token=".config('cockpit.hook_token'))
            ->and($response->json())->not->toHaveKey('native_voice');
    });

    it('start passa o endereço do ditado pelo reconhecimento do Claude, do terminal do assistente', function () {
        config(['cockpit.agent_runner_ws_url' => 'ws://runner-ws']);
        Http::fake(['runner/*' => Http::response(['status' => 'already_running', 'ok' => true, 'native' => false])]);

        $response = $this->postJson('/assistant/start')->assertOk();

        $assistant = Project::where('kind', Project::KIND_ASSISTANT)->first()->agentSessions()->first();
        expect($response->json('dictate_url'))->toBe("ws://runner-ws/ws/dictate/{$assistant->id}?token=".config('cockpit.hook_token'));
    });
});
