<?php

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantCrons;
use App\Domain\Assistant\AssistantWorkspace;
use App\Jobs\FlushAssistantNotices;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Crons do assistente acompanhados pelo Cockpit: cada um que ele cria
// aparece no dock com Parar, o aviso de tarefa concluída manda apagar o que
// a acompanhava, e a lista some junto com o processo (os crons morrem com
// ele). Nada fica órfão disparando até expirar (7 dias).
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir]);
    Process::fake();
    Sleep::fake();
    $this->spawnStatus = 'already_running';
    Http::fake(fn (Request $r) => Http::response(str_ends_with($r->url(), '/sessions') ? ['live' => []] : ['status' => $this->spawnStatus, 'ok' => true]));
    $this->assistant = app(AssistantWorkspace::class)->session();
    $this->assistant->update(['claude_session_id' => 'a1']);
    $this->event = fn (array $body, ?Project $project = null) => $this->withToken('secret')->postJson('/api/agent-events', [
        'project_path' => ($project ?? $this->assistant->project)->path, 'session_id' => 'a1', 'status' => 'running', ...$body,
    ])->assertCreated();
    $this->created = fn (string $id, string $prompt = 'Lembra o usuário da reunião', bool $recurring = true) => ($this->event)([
        'hook_event' => 'PostToolUse',
        'cron' => ['action' => 'created', 'id' => $id, 'cron' => '0 9 * * 1-5', 'prompt' => $prompt, 'recurring' => $recurring, 'human' => 'dias úteis às 9h', 'next_fire_at' => now()->addHour()->getTimestampMs()],
    ]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function cronIds(): array
{
    return array_column(AssistantCrons::active(), 'id');
}

describe('acompanhar', function () {
    it('criado e apagado pelo assistente', function () {
        ($this->created)('job-1');
        ($this->created)('job-2');
        expect(cronIds())->toBe(['job-1', 'job-2'])
            ->and(AssistantCrons::active()[0])->toMatchArray(['cron' => '0 9 * * 1-5', 'human' => 'dias úteis às 9h', 'recurring' => true, 'fired' => 0]);

        ($this->event)(['hook_event' => 'PostToolUse', 'cron' => ['action' => 'deleted', 'id' => 'job-1']]);

        expect(cronIds())->toBe(['job-2']);
    });

    it('cron num projeto (não é o assistente) não entra', function () {
        $project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);

        ($this->event)(['hook_event' => 'PostToolUse', 'cron' => ['action' => 'created', 'id' => 'x', 'cron' => '0 9 * * *', 'prompt' => 'p', 'recurring' => true]], $project);

        expect(cronIds())->toBe([]);
    });

    it('recusa cron torto', function () {
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->project->path, 'session_id' => 'a1', 'status' => 'running', 'cron' => ['action' => 'sumiu', 'id' => 'x']])->assertUnprocessable();
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->assistant->project->path, 'session_id' => 'a1', 'status' => 'running', 'cron' => ['action' => 'created']])->assertUnprocessable();
    });

    it('disparou (o prompt dele abriu o turno): conta; o de uma vez só sai da lista', function () {
        ($this->created)('rec', 'Confere o backup');
        ($this->created)('once', 'Me lembra da reunião', recurring: false);

        ($this->event)(['hook_event' => 'UserPromptSubmit', 'summary' => 'Confere o backup']);
        ($this->event)(['hook_event' => 'UserPromptSubmit', 'summary' => 'Confere o backup']);
        ($this->event)(['hook_event' => 'UserPromptSubmit', 'summary' => 'Me lembra da reunião']);

        expect(cronIds())->toBe(['rec'])
            ->and(AssistantCrons::active()[0]['fired'])->toBe(2)
            ->and(AssistantCrons::active()[0]['last_fired_at'])->not->toBeNull();
    });

    it('prompt longo (o summary vem cortado em 500): reconhece o disparo', function () {
        ($this->created)('rec', str_repeat('lembrete ', 120));

        ($this->event)(['hook_event' => 'UserPromptSubmit', 'summary' => mb_substr(str_repeat('lembrete ', 120), 0, 500)]);

        expect(AssistantCrons::active()[0]['fired'])->toBe(1);
    });

    it('recorrente some depois de 7 dias (o Claude Code expira); o de uma vez só, depois da hora', function () {
        ($this->created)('rec');
        ($this->created)('once', recurring: false);

        $this->travel(2)->hours();
        expect(cronIds())->toBe(['rec']);

        $this->travel(7)->days();
        expect(cronIds())->toBe([]);
    });
});

describe('a lista morre com o processo', function () {
    beforeEach(fn () => ($this->created)('job-1'));

    it('assistente reaberto (processo novo)', function () {
        $this->spawnStatus = 'spawned';

        app(DispatchSessionService::class)->ensureSpawned($this->assistant);

        expect(cronIds())->toBe([]);
    });

    it('assistente já aberto: fica', function () {
        app(DispatchSessionService::class)->ensureSpawned($this->assistant);

        expect(cronIds())->toBe(['job-1']);
    });

    it('processo saiu (aviso do runner)', function () {
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->assistant->id}/exited")->assertOk();

        expect(cronIds())->toBe([]);
    });

    it('processo de um projeto saiu: os crons do assistente ficam', function () {
        $project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
        $session = $project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING]);

        $this->withToken('secret')->postJson("/api/agent-sessions/{$session->id}/exited")->assertOk();

        expect(cronIds())->toBe(['job-1']);
    });

    it('fim da sessão (SessionEnd)', function () {
        ($this->event)(['status' => 'idle', 'hook_event' => 'SessionEnd']);

        expect(cronIds())->toBe([]);
    });

    it('conferência achou o assistente morto', function () {
        $this->assistant->update(['status' => AgentSession::STATUS_RUNNING, 'transcript_path' => '/tmp/t.jsonl']);

        app(SessionLiveness::class)->reconcile();

        expect(cronIds())->toBe([]);
    });
});

describe('tarefa concluída manda apagar o cron que a acompanhava', function () {
    beforeEach(function () {
        $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
        $this->projectSession = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
        $this->task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'roda os testes', 'status' => AssistantTask::STATUS_DONE, 'reply' => 'Passou.']);
    });

    it('o aviso diz qual cron apagar', function () {
        ($this->created)('job-9', "Confere se a tarefa #{$this->task->id} do Loja terminou");
        ($this->created)('job-10', 'Confere se a tarefa #'.($this->task->id + 100).' terminou');

        $text = NotifyAssistant::taskMessage($this->task, $this->projectSession);

        expect($text)->toContain('CronDelete job-9')->not->toContain('job-10');
    });

    it('número parecido não conta (#1 não é #12)', function () {
        ($this->created)('job-9', 'Confere a tarefa #'.$this->task->id.'2');

        expect(NotifyAssistant::taskMessage($this->task, $this->projectSession))->not->toContain('CronDelete');
    });
});

describe('dock', function () {
    it('lista os agendados junto das tarefas', function () {
        ($this->created)('job-1');

        $this->getJson(route('assistant.tasks'))->assertOk()
            ->assertJsonPath('crons.0.id', 'job-1')
            ->assertJsonPath('crons.0.human', 'dias úteis às 9h')
            ->assertJsonPath('crons.0.stopping', false);
    });

    it('Parar pede ao assistente pra apagar e marca "parando"', function () {
        Queue::fake([FlushAssistantNotices::class]);
        ($this->created)('job-1');

        $this->postJson(route('assistant.crons.stop', 'job-1'))->assertOk()->assertJsonPath('crons.0.stopping', true);

        Queue::assertPushed(FlushAssistantNotices::class);
        expect(json_encode(Cache::get('assistant.notices.buffer')))->toContain('CronDelete job-1');
    });

    it('Parar um que não existe: 404', function () {
        $this->postJson(route('assistant.crons.stop', 'nada'))->assertNotFound();
    });
});

it('o assistente pode criar cron de novo; subagente continua negado', function () {
    app(AssistantWorkspace::class)->ensure();
    $deny = json_decode(file_get_contents($this->dir.'/.claude/settings.json'), true)['permissions']['deny'];

    expect($deny)->not->toContain('CronCreate')->not->toContain('CronDelete')->not->toContain('CronList')
        ->toContain('Agent', 'Task');
});
