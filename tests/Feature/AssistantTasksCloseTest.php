<?php

use App\Domain\Assistant\AssistantTasks;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// O assistente lista as tarefas que mandou e fecha as que o usuário
// mandar. Fechar só tira a tarefa do Cockpit: não mexe no projeto.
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
    $this->front = Project::create(['name' => 'Mentor Front', 'slug' => 'mentor-front', 'path' => '/tmp/front-'.uniqid()]);
    $this->api = Project::create(['name' => 'Mentor API', 'slug' => 'mentor-api', 'path' => '/tmp/api-'.uniqid()]);
    $this->front->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_session_id' => 'abc']);
    $this->task = fn (Project $p, string $status, ?string $mode = null, string $text = 'corrige o login') => AssistantTask::create(['project_id' => $p->id, 'instruction' => $text, 'mode' => $mode, 'status' => $status]);
});

function closeTasks($test, array $data)
{
    return $test->withToken('secret')->postJson('/api/assistant/tasks/close', $data);
}

function taskSpawns(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))->map(fn (Request $r) => $r->data())->values()->all();
}

describe('tarefas abertas', function () {
    it('lista só as abertas, da mais antiga pra mais nova, com o projeto e a instrução cortada', function () {
        $pending = ($this->task)($this->front, AssistantTask::STATUS_PENDING, null, str_repeat('a', 300));
        $queued = ($this->task)($this->api, AssistantTask::STATUS_QUEUED, 'plan');
        $planning = ($this->task)($this->front, AssistantTask::STATUS_PLANNING, 'plan');
        $approved = ($this->task)($this->front, AssistantTask::STATUS_APPROVED, 'plan');
        $executing = ($this->task)($this->api, AssistantTask::STATUS_EXECUTING, 'plan');
        ($this->task)($this->front, AssistantTask::STATUS_DONE);
        ($this->task)($this->front, AssistantTask::STATUS_CANCELLED);

        $tasks = $this->withToken('secret')->getJson('/api/assistant/tasks')->assertOk()->json('tasks');

        expect(array_column($tasks, 'id'))->toBe([$pending->id, $queued->id, $planning->id, $approved->id, $executing->id])
            ->and($tasks[0])->toMatchArray(['project' => 'Mentor Front', 'status' => 'pending', 'mode' => null])
            ->and(mb_strlen($tasks[0]['instruction']))->toBeLessThanOrEqual(200)
            ->and($tasks[0])->toHaveKey('created_at')
            ->and($tasks[1])->toMatchArray(['project' => 'Mentor API', 'status' => 'queued', 'mode' => 'plan']);
    });

    it('filtra por projeto', function () {
        $front = ($this->task)($this->front, AssistantTask::STATUS_PENDING);
        ($this->task)($this->api, AssistantTask::STATUS_PENDING);

        $tasks = $this->withToken('secret')->getJson("/api/assistant/tasks?project={$this->front->id}")->assertOk()->json('tasks');

        expect(array_column($tasks, 'id'))->toBe([$front->id]);
    });

    it('sem token, não lista nem fecha', function () {
        $this->getJson('/api/assistant/tasks')->assertUnauthorized();
        $this->postJson('/api/assistant/tasks/close', ['ids' => [1]])->assertUnauthorized();
    });
});

describe('fechar', function () {
    it('fecha, separa as já fechadas e as que não existem, e some da faixa do dock', function () {
        $a = ($this->task)($this->front, AssistantTask::STATUS_PENDING);
        $b = ($this->task)($this->api, AssistantTask::STATUS_PENDING);
        $done = ($this->task)($this->front, AssistantTask::STATUS_DONE);

        closeTasks($this, ['ids' => [$a->id, $b->id, $done->id, 9999]])->assertOk()
            ->assertJson(['closed' => [$a->id, $b->id], 'already' => [$done->id], 'missing' => [9999]]);

        expect($a->fresh()->status)->toBe(AssistantTask::STATUS_CANCELLED)
            ->and($a->fresh()->finished_at)->not->toBeNull()
            ->and($done->fresh()->status)->toBe(AssistantTask::STATUS_DONE)
            ->and($this->get(route('assistant.tasks'))->json('tasks'))->toBe([]);
    });

    it('número repetido conta uma vez', function () {
        $a = ($this->task)($this->front, AssistantTask::STATUS_PENDING);

        closeTasks($this, ['ids' => [$a->id, $a->id, (string) $a->id]])->assertOk()->assertExactJson(['closed' => [$a->id], 'already' => [], 'missing' => []]);
    });

    it('fechar de novo não muda nada', function () {
        $a = ($this->task)($this->front, AssistantTask::STATUS_PENDING);
        closeTasks($this, ['ids' => [$a->id]]);
        $finished = $a->fresh()->finished_at;
        $this->travel(5)->minutes();

        closeTasks($this, ['ids' => [$a->id]])->assertOk()->assertJson(['closed' => [], 'already' => [$a->id]]);

        expect($a->fresh()->finished_at->equalTo($finished))->toBeTrue();
    });

    it('resposta atrasada com a marca não reabre a fechada', function () {
        $a = ($this->task)($this->front, AssistantTask::STATUS_PENDING);
        closeTasks($this, ['ids' => [$a->id]]);

        $done = app(AssistantTasks::class)->complete($this->front, "[Cockpit #{$a->id} concluída] feito");

        expect($done)->toHaveCount(0)->and($a->fresh()->status)->toBe(AssistantTask::STATUS_CANCELLED);
    });

    it('fechar o plano que travava a fila começa a próxima do projeto em modo plano', function () {
        $stuck = ($this->task)($this->front, AssistantTask::STATUS_PLANNING, 'plan');
        $next = ($this->task)($this->front, AssistantTask::STATUS_QUEUED, 'plan', 'planeja o cadastro');

        closeTasks($this, ['ids' => [$stuck->id]])->assertOk();

        expect($next->fresh()->status)->toBe(AssistantTask::STATUS_PLANNING)
            ->and(taskSpawns())->toHaveCount(1)
            ->and(taskSpawns()[0]['permission_mode'])->toBe('plan');
    });

    it('fechar o plano com o projeto no meio de um turno não reinicia por cima: a fila anda quando o turno acabar', function (string $status) {
        $this->front->agentSessions()->latest('id')->first()->update(['status' => $status]);
        $closing = ($this->task)($this->front, AssistantTask::STATUS_EXECUTING, AssistantTask::MODE_PLAN);
        $next = ($this->task)($this->front, AssistantTask::STATUS_QUEUED, AssistantTask::MODE_PLAN, 'próximo plano');

        closeTasks($this, ['ids' => [$closing->id]])->assertOk();

        expect(taskSpawns())->toBe([])
            ->and($next->fresh()->status)->toBe(AssistantTask::STATUS_QUEUED);
    })->with([AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT]);

    it('com outro plano ainda em andamento, a fila continua esperando', function () {
        $stuck = ($this->task)($this->front, AssistantTask::STATUS_PLANNING, 'plan');
        ($this->task)($this->front, AssistantTask::STATUS_PLANNING, 'plan');
        $next = ($this->task)($this->front, AssistantTask::STATUS_QUEUED, 'plan');

        closeTasks($this, ['ids' => [$stuck->id]])->assertOk();

        expect($next->fresh()->status)->toBe(AssistantTask::STATUS_QUEUED)->and(taskSpawns())->toBe([]);
    });

    it('fechar tarefa sem plano não reabre nada', function () {
        $a = ($this->task)($this->front, AssistantTask::STATUS_PENDING);
        ($this->task)($this->front, AssistantTask::STATUS_QUEUED, 'plan');

        closeTasks($this, ['ids' => [$a->id]])->assertOk();

        expect(taskSpawns())->toBe([]);
    });

    it('recusa lista vazia, grande demais ou com algo que não é número', function () {
        closeTasks($this, ['ids' => []])->assertStatus(422);
        closeTasks($this, [])->assertStatus(422);
        closeTasks($this, ['ids' => range(1, 101)])->assertStatus(422);
        closeTasks($this, ['ids' => ['x']])->assertStatus(422);
    });
});

it('a persona anterior (a da main antes desta), sem edição, vira a nova, que sabe fechar tarefas', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    mkdir($dir);
    $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v5.md')));
    file_put_contents("{$dir}/CLAUDE.md", $old);

    app(AssistantWorkspace::class)->writePersonaIn($dir);

    expect(file_get_contents("{$dir}/CLAUDE.md"))->toContain('fechar_tarefas')->not->toBe($old)
        ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old);
});
