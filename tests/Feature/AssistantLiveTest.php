<?php

use App\Domain\Assistant\AssistantSteps;
use App\Domain\Assistant\AssistantWorkspace;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// O que o dock do assistente mostra enquanto ele trabalha: cada passo
// legível, as tarefas que ele mandou pros projetos e o botão de interromper.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.assistant.dir' => $this->dir,
        'cockpit.assistant.name' => 'Jarvis',
    ]);
    Queue::fake();
    $this->techrios = Project::create(['name' => 'TechRios', 'slug' => 'techrios', 'path' => '/tmp/techrios']);
    $this->steps = app(AssistantSteps::class);
});

afterEach(fn () => File::deleteDirectory($this->dir));

describe('passos legíveis', function () {
    it('ferramentas do orquestrador dizem o que fazem e com qual projeto (id ou nome)', function () {
        $id = (string) $this->techrios->id;

        expect($this->steps->describe('mcp__projects__send_instruction', ['project' => $id, 'instruction' => 'Corrige o login']))
            ->toBe(['label' => 'Mandando instrução pro TechRios', 'detail' => 'Corrige o login'])
            ->and($this->steps->describe('mcp__projects__list_projects', []))->toBe(['label' => 'Vendo os projetos', 'detail' => null])
            ->and($this->steps->describe('mcp__projects__get_project', ['project' => 'techrios'])['label'])->toBe('Lendo o TechRios')
            ->and($this->steps->describe('mcp__projects__get_task', ['task' => 12])['label'])->toBe('Lendo a resposta da tarefa #12')
            ->and($this->steps->describe('mcp__projects__ver_terminal', ['project' => $id])['label'])->toBe('Olhando o terminal do TechRios')
            ->and($this->steps->describe('mcp__projects__teclar', ['project' => $id, 'keys' => ['down', 'enter']]))
            ->toBe(['label' => 'Teclando no TechRios', 'detail' => 'down, enter'])
            ->and($this->steps->describe('mcp__projects__reiniciar', ['project' => $id])['label'])->toBe('Reiniciando o TechRios')
            ->and($this->steps->describe('mcp__projects__containers', ['project' => $id, 'acao' => 'recreate'])['label'])->toBe('Recriando os containers do TechRios')
            ->and($this->steps->describe('mcp__projects__containers', ['project' => $id, 'acao' => 'up'])['label'])->toBe('Subindo os containers do TechRios')
            ->and($this->steps->describe('mcp__projects__logs', ['project' => $id])['label'])->toBe('Lendo os logs do TechRios')
            ->and($this->steps->describe('mcp__projects__abrir_pr', ['project' => $id, 'titulo' => 'Corrige login']))
            ->toBe(['label' => 'Abrindo PR do TechRios', 'detail' => 'Corrige login'])
            ->and($this->steps->describe('mcp__projects__trocar_conta', ['project' => $id, 'tipo' => 'claude', 'conta' => 'aguia']))
            ->toBe(['label' => 'Trocando a conta do TechRios', 'detail' => 'claude: aguia'])
            ->and($this->steps->describe('mcp__projects__frente', ['project' => $id, 'acao' => 'criar', 'nome' => 'pix']))
            ->toBe(['label' => 'Criando frente no TechRios', 'detail' => 'pix'])
            ->and($this->steps->describe('mcp__projects__frente', ['project' => $id, 'acao' => 'encerrar'])['label'])->toBe('Encerrando a frente TechRios')
            ->and($this->steps->describe('mcp__projects__chat', ['project' => $id, 'acao' => 'fechar'])['label'])->toBe('Fechando o chat do TechRios')
            ->and($this->steps->describe('mcp__projects__chat', ['project' => $id, 'acao' => 'conversas'])['label'])->toBe('Vendo as conversas do TechRios')
            ->and($this->steps->describe('mcp__projects__chat', ['project' => $id, 'acao' => 'trocar', 'conversa' => 'nova'])['label'])->toBe('Trocando a conversa do TechRios');
    });

    it('acha o projeto também pelo slug (nome da pasta), mostrando o nome cadastrado', function () {
        Project::create(['name' => 'Porto Fácil', 'slug' => 'taxa-porto', 'path' => '/tmp/taxa-porto']);

        expect($this->steps->describe('mcp__projects__logs', ['project' => 'Taxa Porto'])['label'])->toBe('Lendo os logs do Porto Fácil');
    });

    it('projeto que não existe aparece como veio', function () {
        expect($this->steps->describe('mcp__projects__get_project', ['project' => 'Porto Fácil'])['label'])->toBe('Lendo o Porto Fácil')
            ->and($this->steps->describe('mcp__projects__get_project', ['project' => '999'])['label'])->toBe('Lendo o projeto 999');
    });

    it('ferramentas comuns trazem o comando, o arquivo ou a busca como detalhe', function () {
        expect($this->steps->describe('Bash', ['command' => 'git status']))->toBe(['label' => 'Rodando comando', 'detail' => 'git status'])
            ->and($this->steps->describe('Read', ['file_path' => '/app/x.php']))->toBe(['label' => 'Lendo o código', 'detail' => '/app/x.php'])
            ->and($this->steps->describe('Grep', ['pattern' => 'login']))->toBe(['label' => 'Buscando no código', 'detail' => 'login'])
            ->and($this->steps->describe('WebSearch', ['query' => 'laravel 12']))->toBe(['label' => 'Pesquisando', 'detail' => 'laravel 12']);
    });

    it('ferramenta MCP desconhecida ganha nome legível; o resto, um rótulo genérico', function () {
        expect($this->steps->describe('mcp__github__create_issue', []))->toBe(['label' => 'Usando github · create issue', 'detail' => null])
            ->and($this->steps->describe('Inventada', [])['label'])->toBe('Trabalhando');
    });

    it('detalhe longo é cortado', function () {
        $detail = $this->steps->describe('Bash', ['command' => str_repeat('a', 900)])['detail'];

        expect(mb_strlen($detail))->toBeLessThanOrEqual(501)->and($detail)->toEndWith('…');
    });
});

describe('passo ao vivo no broadcast', function () {
    beforeEach(function () {
        $this->assistant = app(AssistantWorkspace::class)->session();
        $this->event = fn (string $path, array $data) => $this->withToken('secret')->postJson('/api/agent-events', [
            'project_path' => $path,
            'session_id' => 'abc',
            'status' => 'running',
            ...$data,
        ]);
    });

    it('o passo do assistente vai descrito no broadcast, com a narração, sem ir pro banco', function () {
        Event::fake([AgentSessionUpdated::class]);

        ($this->event)($this->dir, [
            'activity' => 'Usando projects',
            'hook_event' => 'PreToolUse',
            'step' => ['tool' => 'mcp__projects__ver_terminal', 'input' => ['project' => 'TechRios'], 'narration' => 'Vou ver se travou.', 'thinking' => 'Talvez um menu.'],
        ])->assertCreated();

        Event::assertDispatched(AgentSessionUpdated::class, function (AgentSessionUpdated $e) {
            $data = $e->broadcastWith();

            return $data['hook_event'] === 'PreToolUse' && $data['step'] === [
                'tool' => 'mcp__projects__ver_terminal',
                'label' => 'Olhando o terminal do TechRios',
                'detail' => null,
                'narration' => 'Vou ver se travou.',
                'thinking' => 'Talvez um menu.',
            ];
        });
        expect($this->assistant->fresh()->activity)->toBe('Usando projects');
    });

    it('passo de outro projeto não vai no broadcast', function () {
        $session = AgentSession::create(['project_id' => $this->techrios->id, 'claude_session_id' => 'abc', 'status' => 'running']);

        expect((new AgentSessionUpdated($session, null, ['tool' => 'Bash', 'input' => ['command' => 'ls']], 'PreToolUse'))->broadcastWith())
            ->toMatchArray(['step' => null, 'hook_event' => 'PreToolUse']);
    });

    it('recusa passo malformado', function () {
        ($this->event)($this->dir, ['step' => ['tool' => ['x']]])->assertStatus(422);
        ($this->event)($this->dir, ['step' => 'texto'])->assertStatus(422);
    });
});

describe('interromper', function () {
    it('interrompe o turno do assistente pelo runner e marca como encerrado', function () {
        $assistant = app(AssistantWorkspace::class)->session();
        $assistant->update(['status' => AgentSession::STATUS_RUNNING, 'activity' => 'Rodando comando']);
        Http::fake(['runner/*' => Http::response(['ok' => true])]);
        Event::fake([AgentSessionUpdated::class]);

        $this->postJson(route('assistant.interrupt'))->assertOk()->assertJson(['interrupted' => true]);

        // No chat, um Esc no texto não interrompia nada (e grudava na próxima mensagem).
        Http::assertSent(fn (Request $r) => $r->url() === "http://runner/sessions/{$assistant->id}/interrupt");
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/input'));
        expect($assistant->fresh())->status->toBe(AgentSession::STATUS_IDLE)->activity->toBeNull();
        Event::assertDispatched(AgentSessionUpdated::class, fn ($e) => $e->agentSession->is($assistant) && $e->broadcastWith()['hook_event'] === 'Interrupt');
    });

    it('sem terminal vivo não marca nada', function () {
        $assistant = app(AssistantWorkspace::class)->session();
        $assistant->update(['status' => AgentSession::STATUS_RUNNING]);
        Http::fake(['runner/*' => Http::response(['ok' => false])]);

        $this->postJson(route('assistant.interrupt'))->assertOk()->assertJson(['interrupted' => false]);

        expect($assistant->fresh()->status)->toBe(AgentSession::STATUS_RUNNING);
    });

    it('agent-runner fora do ar não vira 500', function () {
        app(AssistantWorkspace::class)->session();
        Http::fake(['runner/*' => Http::response('', 500)]);

        $this->postJson(route('assistant.interrupt'))->assertOk()->assertJson(['interrupted' => false]);
    });
});

describe('estado real pra ressincronizar o dock', function () {
    it('devolve a sessão do assistente no mesmo formato do broadcast, com a última resposta', function () {
        $assistant = app(AssistantWorkspace::class)->session();
        $assistant->update(['status' => AgentSession::STATUS_RUNNING, 'summary' => 'roda os testes', 'activity' => 'Rodando comando', 'last_message' => 'Pronto.']);

        $this->getJson(route('assistant.state'))->assertOk()
            ->assertJsonPath('agent_session.status', AgentSession::STATUS_RUNNING)
            ->assertJsonPath('agent_session.summary', 'roda os testes')
            ->assertJsonPath('agent_session.activity', 'Rodando comando')
            ->assertJsonPath('last_message', 'Pronto.');
    });
});

describe('tarefas em andamento', function () {
    it('tarefas de plano também aparecem (na fila, planejando, aprovadas, executando), com o modo', function () {
        $this->techrios->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING]);
        foreach ([AssistantTask::STATUS_QUEUED, AssistantTask::STATUS_PLANNING, AssistantTask::STATUS_APPROVED, AssistantTask::STATUS_EXECUTING] as $status) {
            AssistantTask::create(['project_id' => $this->techrios->id, 'instruction' => $status, 'mode' => AssistantTask::MODE_PLAN, 'status' => $status]);
        }
        AssistantTask::create(['project_id' => $this->techrios->id, 'instruction' => 'feita', 'mode' => AssistantTask::MODE_PLAN, 'status' => AssistantTask::STATUS_DONE]);

        $this->getJson(route('assistant.tasks'))->assertOk()
            ->assertJsonCount(4, 'tasks')
            ->assertJsonPath('tasks.0.mode', 'plan')
            ->assertJsonPath('tasks.1.task_status', AssistantTask::STATUS_PLANNING);
    });

    it('lista só as pendentes, com o projeto e o que ele está fazendo agora', function () {
        $this->techrios->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
        $this->techrios->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING, 'activity' => 'Editando']);
        $pending = AssistantTask::create(['project_id' => $this->techrios->id, 'instruction' => 'Corrige o login']);
        AssistantTask::create(['project_id' => $this->techrios->id, 'instruction' => 'antiga', 'status' => AssistantTask::STATUS_DONE]);

        $this->getJson(route('assistant.tasks'))->assertOk()
            ->assertJsonCount(1, 'tasks')
            ->assertJsonPath('tasks.0.id', $pending->id)
            ->assertJsonPath('tasks.0.instruction', 'Corrige o login')
            ->assertJsonPath('tasks.0.project.name', 'TechRios')
            ->assertJsonPath('tasks.0.project.id', $this->techrios->id)
            ->assertJsonPath('tasks.0.status', AgentSession::STATUS_RUNNING)
            ->assertJsonPath('tasks.0.activity', 'Editando');
    });
});
