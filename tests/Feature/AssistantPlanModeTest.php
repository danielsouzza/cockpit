<?php

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Events\ApprovalUpdated;
use App\Jobs\AdvanceAssistantTask;
use App\Jobs\ExecuteApprovedPlan;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// "Planeja X" pelo assistente: o projeto reabre em modo plano de verdade, o
// plano vai pro modal e, aprovado, ele reabre no auto e executa.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    Sleep::fake();
    Queue::fake();
    Http::fake([
        'runner/sessions' => Http::response(['live' => []]),
        'runner/sessions/*/spawn' => Http::response(['status' => 'spawned']),
        'runner/sessions/*/input' => Http::response(['ok' => true]),
        '*' => Http::response([]),
    ]);
    $this->project = Project::create(['name' => 'TechRios', 'slug' => 'techrios', 'path' => '/tmp/techrios-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_session_id' => 'abc']);
    $this->instruct = fn (array $data) => $this->withToken('secret')
        ->postJson("/api/assistant/projects/{$this->project->id}/instructions", ['text' => 'planeja o login social', ...$data]);
});

function spawns(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))->map(fn (Request $r) => $r->data())->values()->all();
}

function typed(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/input'))->map(fn (Request $r) => $r['data'])->reject(fn ($d) => $d === "\r")->values()->all();
}

function finishTurn($test, string $status = 'awaiting_review', ?string $message = null): void
{
    $test->withToken('secret')->postJson('/api/agent-events', array_filter([
        'project_path' => $test->project->path,
        'session_id' => 'abc',
        'status' => $status,
        'last_message' => $message,
    ]))->assertCreated();
}

it('projeto livre: reabre em modo plano continuando a conversa e digita o pedido de plano, sem subagente', function () {
    ($this->instruct)(['mode' => 'plan'])->assertOk()->assertJson(['ok' => true, 'queued' => false]);

    $task = AssistantTask::sole();
    expect($task)->mode->toBe('plan')->status->toBe(AssistantTask::STATUS_PLANNING)
        ->and(spawns())->toHaveCount(1)
        ->and(spawns()[0]['permission_mode'])->toBe('plan')
        ->and(spawns()[0]['restart'])->toBeTrue()
        ->and(spawns()[0]['resume_session_id'])->toBe('abc')
        ->and(typed()[0])->toStartWith("[Cockpit #{$task->id}]")
        ->toContain('ExitPlanMode')
        ->toContain("[Cockpit #{$task->id} concluída]")
        ->not->toContain('segundo plano')
        ->toEndWith("Tarefa:\nplaneja o login social")
        // o modo só vale neste spawn: a sessão não fica presa em plano
        ->and($this->session->fresh()->permission_mode)->toBeNull();
});

it('modo direto continua igual: subagente em segundo plano, sem reabrir', function () {
    ($this->instruct)([])->assertOk();

    expect(AssistantTask::sole())->mode->toBeNull()->status->toBe(AssistantTask::STATUS_PENDING)
        ->and(spawns()[0]['restart'])->toBeFalse()
        ->and(spawns()[0]['permission_mode'])->toBeNull()
        ->and(typed()[0])->toContain('segundo plano');
});

describe('projeto ocupado', function () {
    beforeEach(fn () => $this->session->update(['status' => AgentSession::STATUS_RUNNING, 'summary' => 'corrige o checkout', 'activity' => 'Editando']));

    it('sem dizer o que fazer, recusa contando o que ele está fazendo, pro assistente perguntar', function () {
        ($this->instruct)(['mode' => 'plan'])->assertStatus(409)
            ->assertJson(['busy' => true, 'doing' => 'corrige o checkout'])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'corrige o checkout') && str_contains($m, 'interromp') && str_contains($m, 'fila'));

        expect(AssistantTask::count())->toBe(0)->and(spawns())->toBeEmpty();
    });

    it('fila: guarda a tarefa e só abre em modo plano quando ele terminar o turno', function () {
        ($this->instruct)(['mode' => 'plan', 'if_busy' => 'queue'])->assertOk()->assertJson(['queued' => true]);

        $task = AssistantTask::sole();
        expect($task->status)->toBe(AssistantTask::STATUS_QUEUED)->and(spawns())->toBeEmpty();

        finishTurn($this);
        Queue::assertPushed(AdvanceAssistantTask::class, fn ($job) => $job->projectId === $this->project->id);
        app()->call([new AdvanceAssistantTask($this->project->id), 'handle']);

        expect($task->fresh()->status)->toBe(AssistantTask::STATUS_PLANNING)
            ->and(spawns()[0]['permission_mode'])->toBe('plan')
            ->and(typed()[0])->toContain('ExitPlanMode');
    });

    it('interromper: reabre em modo plano na hora', function () {
        ($this->instruct)(['mode' => 'plan', 'if_busy' => 'interrupt'])->assertOk()->assertJson(['queued' => false]);

        expect(AssistantTask::sole()->status)->toBe(AssistantTask::STATUS_PLANNING)
            ->and(spawns()[0])->toMatchArray(['permission_mode' => 'plan', 'restart' => true]);
    });

    it('recusa if_busy desconhecido', function () {
        ($this->instruct)(['mode' => 'plan', 'if_busy' => 'talvez'])->assertStatus(422);
        ($this->instruct)(['mode' => 'rascunho'])->assertStatus(422);
    });

    it('com outra tarefa de plano em andamento, a nova espera mesmo após o fim do turno', function () {
        AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'antes', 'mode' => 'plan', 'status' => AssistantTask::STATUS_EXECUTING]);
        $queued = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'depois', 'mode' => 'plan', 'status' => AssistantTask::STATUS_QUEUED]);

        app()->call([new AdvanceAssistantTask($this->project->id), 'handle']);

        expect($queued->fresh()->status)->toBe(AssistantTask::STATUS_QUEUED)->and(spawns())->toBeEmpty();
    });
});

describe('aprovação do plano', function () {
    beforeEach(function () {
        $this->task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'login social', 'mode' => 'plan', 'status' => AssistantTask::STATUS_PLANNING]);
        $this->approval = app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => '# Plano']]);
    });

    it('o modal sabe que o plano é de uma tarefa do assistente', function () {
        $this->getJson(route('approvals.index'))->assertJsonPath('approvals.0.task.id', $this->task->id);
    });

    it('e sabe ao vivo, no aviso da criação', function () {
        Event::fake([ApprovalUpdated::class]);

        $approval = app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => '# Outro']]);

        Event::assertDispatched(ApprovalUpdated::class, fn (ApprovalUpdated $e) => $e->broadcastWith()['approval']['id'] === $approval->id
            && $e->broadcastWith()['approval']['task'] === ['id' => $this->task->id]);
    });

    it('aprovar encerra o turno do plano e, no fim dele, reabre no auto pra executar', function () {
        $this->postJson(route('approvals.answer', $this->approval), ['decision' => 'allow'])->assertOk();

        $output = $this->approval->fresh()->hook_output['hookSpecificOutput'];
        expect($output['permissionDecision'])->toBe('deny')
            ->and($output['permissionDecisionReason'])->toContain('aprovado')->toContain('auto')
            ->and($this->task->fresh()->status)->toBe(AssistantTask::STATUS_APPROVED);

        // o turno acaba; mesmo que ele escreva a marca agora, a tarefa não fecha
        finishTurn($this, message: "[Cockpit #{$this->task->id} concluída]\nnada ainda");
        expect($this->task->fresh()->status)->toBe(AssistantTask::STATUS_APPROVED);
        Queue::assertNotPushed(NotifyAssistant::class);
        Queue::assertPushed(AdvanceAssistantTask::class, fn ($job) => $job->projectId === $this->project->id);
        // é tarefa do assistente: quem reabre é o AdvanceAssistantTask, não o do plano do próprio terminal
        Queue::assertNotPushed(ExecuteApprovedPlan::class);

        app()->call([new AdvanceAssistantTask($this->project->id), 'handle']);

        expect($this->task->fresh()->status)->toBe(AssistantTask::STATUS_EXECUTING)
            ->and(spawns()[0])->toMatchArray(['permission_mode' => 'auto', 'restart' => true, 'resume_session_id' => 'abc'])
            ->and(typed()[0])->toContain('aprovado')->toContain("[Cockpit #{$this->task->id} concluída]");

        finishTurn($this, message: "[Cockpit #{$this->task->id} concluída]\nLogin social pronto.");
        expect($this->task->fresh())->status->toBe(AssistantTask::STATUS_DONE)->reply->toBe('Login social pronto.');
        Queue::assertPushed(NotifyAssistant::class, fn ($job) => $job->taskId === $this->task->id);
    });

    it('permissão pedida durante o planejamento é só permissão: permitir não aprova o plano', function () {
        $permission = app(Approvals::class)->create($this->project, 'permission', 'WebFetch', ['tool_input' => ['url' => 'https://x']]);

        $this->postJson(route('approvals.answer', $permission), ['decision' => 'allow'])->assertOk();

        expect($permission->fresh()->hook_output['hookSpecificOutput']['decision']['behavior'])->toBe('allow')
            ->and($this->task->fresh()->status)->toBe(AssistantTask::STATUS_PLANNING);
        $this->getJson(route('approvals.index'))->assertJsonPath('approvals.0.task.id', $this->task->id);
    });

    it('rejeitar com comentário segue como antes e a tarefa continua planejando', function () {
        $this->postJson(route('approvals.answer', $this->approval), ['decision' => 'deny', 'message' => 'faltou o Google'])->assertOk();

        expect($this->approval->fresh()->hook_output['hookSpecificOutput']['permissionDecisionReason'])->toBe('faltou o Google')
            ->and($this->task->fresh()->status)->toBe(AssistantTask::STATUS_PLANNING);
    });

    it('plano aprovado no próprio terminal: executa ali e a marca fecha a tarefa', function () {
        finishTurn($this, message: "[Cockpit #{$this->task->id} concluída]\nfeito");

        expect($this->task->fresh()->status)->toBe(AssistantTask::STATUS_DONE);
    });

    it('o assistente avisa que o plano está pronto pra aprovar', function () {
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);

        expect(NotifyAssistant::message($this->session->fresh('project'), AgentSession::STATUS_NEEDS_INPUT))
            ->toContain('plano')->toContain('TechRios')->toContain('aprovar');
    });
});

// Plano do próprio terminal (sem tarefa do assistente), aprovado no modal:
// o Claude Code sai do plano pro modo manual quando o hook libera o
// ExitPlanMode, então o Cockpit nega com o motivo de aprovado e reabre o
// terminal no auto no fim do turno, como já faz com as tarefas.
describe('plano do próprio terminal aprovado no modal', function () {
    beforeEach(function () {
        $this->approval = app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => '# Plano']]);
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);
    });

    it('aprovar: nega o ExitPlanMode com o motivo de aprovado e, no fim do turno, reabre no auto e manda executar', function () {
        app(Approvals::class)->answer($this->approval, ['decision' => 'allow']);

        expect($this->approval->fresh()->hook_output['hookSpecificOutput'])->toBe([
            'hookEventName' => 'PreToolUse', 'permissionDecision' => 'deny', 'permissionDecisionReason' => Approvals::PLAN_APPROVED_REASON,
        ]);

        finishTurn($this);
        Queue::assertPushed(ExecuteApprovedPlan::class, 1);
        Queue::pushed(ExecuteApprovedPlan::class)->first()->handle(app(DispatchSessionService::class));

        expect(spawns())->toHaveCount(1)
            ->and(spawns()[0]['permission_mode'])->toBe('auto')
            ->and(spawns()[0]['restart'])->toBeTrue()
            ->and(spawns()[0]['resume_session_id'])->toBe('abc')
            ->and(typed())->toBe([Approvals::PLAN_EXECUTE_PROMPT]);
    });

    it('só uma vez: o turno seguinte não reabre de novo', function () {
        app(Approvals::class)->answer($this->approval, ['decision' => 'allow']);

        finishTurn($this);
        finishTurn($this);

        Queue::assertPushed(ExecuteApprovedPlan::class, 1);
    });

    it('rejeitar: segue no modo plano com o comentário, nada reabre', function () {
        app(Approvals::class)->answer($this->approval, ['decision' => 'deny', 'message' => 'faltou o teste']);

        finishTurn($this);

        Queue::assertNotPushed(ExecuteApprovedPlan::class);
    });

    it('turno que só continua rodando (sem terminar) ainda não reabre', function () {
        app(Approvals::class)->answer($this->approval, ['decision' => 'allow']);

        finishTurn($this, 'running');

        Queue::assertNotPushed(ExecuteApprovedPlan::class);
    });
});
