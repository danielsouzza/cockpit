<?php

use App\Domain\Agents\Accounts\AccountFailover;
use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantTasks;
use App\Domain\Assistant\AssistantWorkspace;
use App\Jobs\FlushAssistantNotices;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Gasto de tokens: o tamanho da conversa multiplica cada turno, então a
// sessão compacta cedo (Claude Code: janela, % e compactação no sono), os
// avisos ao assistente não se repetem e chegam juntos, e o que é colado
// no contexto dele é enxuto.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir]);
    Process::fake();
    Sleep::fake();
    $this->live = [];
    Http::fake(fn (Request $r) => match (true) {
        str_ends_with($r->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_contains($r->url(), '/accounts/') => Http::response(['logged_in' => true]),
        str_ends_with($r->url(), '/input') => Http::response(['ok' => true]),
        default => Http::response(['status' => 'already_running', 'ok' => true]),
    });
    $this->project = Project::create(['name' => 'Tech Rios', 'slug' => 'tech-rios', 'path' => '/tmp/techrios-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING, 'claude_session_id' => 'abc', 'claude_account_id' => ClaudeAccount::primary()->id]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function inputs(): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/input') && $r['data'] !== "\r")->map(fn (Request $r) => $r['data'])->values()->all();
}

function spawnBody(): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_ends_with($r->url(), '/spawn'))?->data() ?? [];
}

describe('conversa limitada (compactação do Claude Code)', function () {
    it('assistente: janela de 100 mil, compacta a 60%, compactação no sono', function () {
        $assistant = app(AssistantWorkspace::class)->session();

        app(DispatchSessionService::class)->ensureSpawned($assistant);

        expect(spawnBody()['context'])->toBe(['window' => 100000, 'pct' => 60, 'sleep' => true, 'min_tokens' => 30000, 'tool_search' => false]);
    });

    it('projeto: janela de 200 mil, compactação no sono', function () {
        app(DispatchSessionService::class)->ensureSpawned($this->session);

        expect(spawnBody()['context'])->toBe(['window' => 200000, 'pct' => null, 'sleep' => true, 'min_tokens' => 60000]);
    });

    it('vem da configuração', function () {
        config(['cockpit.context.project.window' => 150000]);

        app(DispatchSessionService::class)->ensureSpawned($this->session);

        expect(spawnBody()['context']['window'])->toBe(150000);
    });
});

describe('tamanho do contexto à vista', function () {
    it('o fim de turno grava o tamanho da conversa; o assistente vê no projeto', function () {
        Queue::fake();
        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review', 'context_tokens' => 182345])->assertCreated();

        expect($this->session->fresh()->context_tokens)->toBe(182345);
        $this->withToken('secret')->getJson("/api/assistant/projects/{$this->project->id}")->assertJsonPath('context_tokens', 182345);
        $this->withToken('secret')->getJson('/api/assistant/projects')->assertJsonPath('projects.0.context_tokens', 182345);
    });

    it('evento sem o tamanho não apaga o último', function () {
        Queue::fake();
        $this->session->update(['context_tokens' => 50000]);

        $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'running'])->assertCreated();

        expect($this->session->fresh()->context_tokens)->toBe(50000);
    });

    it('projeto muito acima da janela (compactação não está agindo): o assistente fica sabendo, uma vez', function () {
        Queue::fake([NotifyAssistant::class]);
        $event = fn (int $tokens) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => 'awaiting_review', 'context_tokens' => $tokens]);

        $event(230000);
        Queue::assertNotPushed(NotifyAssistant::class, fn ($j) => str_contains((string) $j->notice, 'contexto'));

        $event(260000);
        $event(270000);
        Queue::assertPushed(NotifyAssistant::class, fn ($j) => str_contains((string) $j->notice, 'Tech Rios') && str_contains((string) $j->notice, '260 mil'));
        Queue::assertPushed(NotifyAssistant::class, 1);
    });
});

describe('avisos que não se repetem', function () {
    it('o mesmo limite reportado duas vezes conta uma vez', function () {
        Queue::fake([NotifyAssistant::class]);
        Setting::put(AccountFailover::SETTING, true);
        $msg = ['message' => "You've hit your 5-hour limit · resets 5:30pm (UTC)"];

        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/limit", $msg)->assertOk();
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/limit", $msg)->assertOk();

        Queue::assertPushed(NotifyAssistant::class, 1);
    });

    it('o mesmo pedido esperando o usuário avisa uma vez; pedido novo avisa de novo', function () {
        Queue::fake([NotifyAssistant::class]);
        $event = fn (string $status) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => $status]);
        $approvals = app(Approvals::class);

        $approvals->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        $event('needs_input');
        $event('running');
        $event('needs_input');
        Queue::assertPushed(NotifyAssistant::class, 1);

        $event('running');
        $approvals->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'rm x']]);
        $event('needs_input');
        Queue::assertPushed(NotifyAssistant::class, 2);
    });

    it('esperando o usuário sem pedido no Cockpit (menu do terminal): avisa na mudança de status, como antes', function () {
        Queue::fake([NotifyAssistant::class]);
        $event = fn (string $status) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', 'status' => $status]);

        $event('needs_input');
        $event('needs_input');
        Queue::assertPushed(NotifyAssistant::class, 1);
    });
});

describe('avisos juntos num turno só', function () {
    beforeEach(function () {
        Queue::fake([FlushAssistantNotices::class]);
        $this->assistant = app(AssistantWorkspace::class)->session();
        $this->live = [(string) $this->assistant->id];
        $this->notify = fn (?string $notice) => (new NotifyAssistant($this->session->id, 'awaiting_review', null, $notice))->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
        $this->flush = fn () => (new FlushAssistantNotices)->handle(app(AssistantWorkspace::class), app(SessionLiveness::class));
    });

    it('três avisos em sequência viram uma mensagem só', function () {
        ($this->notify)('Um.');
        ($this->notify)('Dois.');
        ($this->notify)('Três.');
        Queue::assertPushed(FlushAssistantNotices::class, 1);
        expect(inputs())->toBe([]);

        ($this->flush)();

        expect(inputs())->toBe(["[Cockpit] 3 avisos:\n1. Um.\n2. Dois.\n3. Três."]);
    });

    it('aviso sozinho sai igual a antes', function () {
        ($this->notify)('Um.');
        ($this->flush)();

        expect(inputs())->toBe(['[Cockpit] Um.']);
    });

    it('depois de enviar, o próximo aviso agenda de novo; nada guardado, nada enviado', function () {
        ($this->notify)('Um.');
        ($this->flush)();
        ($this->flush)();
        ($this->notify)('Dois.');

        Queue::assertPushed(FlushAssistantNotices::class, 2);
        expect(inputs())->toBe(['[Cockpit] Um.']);
    });

    it('assistente fechado na hora de enviar: descarta (ninguém ouvindo), como antes', function () {
        ($this->notify)('Um.');
        $this->live = [];
        ($this->flush)();
        $this->live = [(string) $this->assistant->id];
        ($this->flush)();

        expect(inputs())->toBe([]);
    });
});

describe('o que entra no contexto do assistente', function () {
    it('resposta de tarefa colada no aviso até 2500 caracteres; maior, ler só o que precisa', function () {
        $task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'x', 'status' => 'done', 'reply' => str_repeat('a', 2500)]);
        expect(NotifyAssistant::taskMessage($task, $this->session->load('project')))->toContain(str_repeat('a', 2500));

        $task->update(['reply' => str_repeat('a', 2501)]);
        expect(NotifyAssistant::taskMessage($task->fresh(), $this->session))
            ->not->toContain(str_repeat('a', 2501))
            ->toContain("get_task({$task->id})")
            ->toContain('só o que precisa');
    });

    it('get_task em partes de 12 mil caracteres', function () {
        expect(AssistantTasks::PART)->toBe(12000);
    });
});

it('a persona anterior (v2), sem edição, vira a nova, que lê só o que precisa e consulta o Cockpit', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    mkdir($dir);
    $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v2.md')));
    file_put_contents("{$dir}/CLAUDE.md", $old);

    app(AssistantWorkspace::class)->writePersonaIn($dir);

    expect(file_get_contents("{$dir}/CLAUDE.md"))->toContain('só')->toContain('compactada')->not->toBe($old)
        ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old);
    File::deleteDirectory($dir);
});
