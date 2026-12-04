<?php

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Projects\Services\PullRequestService;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

// Poderes do assistente sobre os projetos, com a trava no servidor (não só
// na persona): PR nunca empurra pra base, teclar não responde pedido que
// venceu, reiniciar diz a verdade e não corta trabalho, "ocupado" inclui a
// tarefa que roda em subagente, conta no limite aparece, e ação que só o
// usuário pede não sai de turno aberto por aviso de projeto.
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir, 'cockpit.whatsapp.url' => 'http://whatsapp:8093']);
    Sleep::fake();
    $this->branch = 'feat/login';
    $this->originHead = 'origin/main';
    $this->porcelain = '';
    $this->pushes = 0;
    Process::fake(function (PendingProcess $process) {
        $command = json_encode($process->command);
        if (str_contains($command, '"push"')) {
            $this->pushes++;
        }

        return match (true) {
            str_contains($command, 'show-current') => Process::result("{$this->branch}\n"),
            str_contains($command, 'get-url') => Process::result("git@github.com:acme/loja.git\n"),
            str_contains($command, 'symbolic-ref') => Process::result("{$this->originHead}\n"),
            str_contains($command, '--porcelain') => Process::result($this->porcelain),
            default => Process::result(''),
        };
    });
    $this->live = [];
    $this->spawn = ['status' => 'spawned'];
    Http::fake(fn (Request $r) => match (true) {
        str_starts_with($r->url(), 'http://whatsapp:8093') => Http::response(['sent' => true, 'to' => '5592999999999']),
        str_ends_with($r->url(), '/sessions') => Http::response(['live' => $this->live]),
        str_ends_with($r->url(), '/spawn') => is_array($this->spawn) ? Http::response($this->spawn) : Http::response([], 500),
        str_ends_with($r->url(), '/keys') => Http::response(['ok' => true]),
        (bool) preg_match('~/accounts/[a-z0-9-]+$~', $r->url()) => Http::response(['logged_in' => true]),
        str_starts_with($r->url(), 'https://api.github.com') => Http::response(['number' => 7, 'html_url' => 'https://github.com/acme/loja/pull/7']),
        default => Http::response(['ok' => true]),
    });
    Integration::create(['driver' => 'github', 'name' => 'Work', 'credentials' => 'tok', 'external_user_id' => 'work']);
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_AWAITING_REVIEW, 'claude_session_id' => 'p1']);
    $this->api = fn (string $method, string $uri, array $data = []) => $this->withToken('secret')->json($method, "/api/assistant/projects/{$this->project->id}{$uri}", $data);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function pushed(): bool
{
    return test()->pushes > 0;
}

/** Texto entregue a uma sessão (chat: /prompt; terminal: /input sem o Enter). */
function deliveredTexts(): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), '/prompt') || (str_ends_with($r->url(), '/input') && $r['data'] !== "\r"))
        ->map(fn (Request $r) => $r['text'] ?? $r['data'])->values()->all();
}

function powersSpawnBodies(): array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))->map(fn (Request $r) => $r->data())->values()->all();
}

describe('PR nunca empurra pra base', function () {
    it('na branch base: recusa sem push', function () {
        $this->branch = 'main';

        expect(fn () => app(PullRequestService::class)->create($this->project, 'Corrige', null, 'main', [], false))
            ->toThrow(RuntimeException::class, 'main');
        expect(pushed())->toBeFalse();
    });

    it('na branch padrão do repositório, mesmo com outra base: recusa sem push', function () {
        $this->branch = 'main';

        expect(fn () => app(PullRequestService::class)->create($this->project, 'Corrige', null, 'develop', [], false))
            ->toThrow(RuntimeException::class);
        expect(pushed())->toBeFalse();
    });

    it('na base pedida, mesmo não sendo a padrão: recusa sem push', function () {
        $this->branch = 'develop';

        expect(fn () => app(PullRequestService::class)->create($this->project, 'Corrige', null, 'develop', [], false))
            ->toThrow(RuntimeException::class, 'develop');
        expect(pushed())->toBeFalse();
    });

    it('numa branch própria: empurra e abre', function () {
        expect(app(PullRequestService::class)->create($this->project, 'Corrige', null, 'main', [], false)['number'])->toBe(7)
            ->and(pushed())->toBeTrue();
    });

    it('pelo assistente, com mudança sem commit: recusa e diz o que fazer', function () {
        $this->porcelain = " M app/Login.php\n?? novo.php\n";

        ($this->api)('POST', '/pull-request', ['title' => 'Corrige', 'base' => 'main'])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '2') && str_contains($m, 'commit'));
        expect(pushed())->toBeFalse();
    });
});

describe('pedido vencido continua do usuário', function () {
    beforeEach(function () {
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'rm -rf build']]);
        app(Approvals::class)->expire($approval);
    });

    it('venceu e o terminal ainda pergunta: não tecla nem manda instrução por cima', function () {
        ($this->api)('POST', '/keys', ['keys' => ['1', 'enter']])->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'venceu'));
        ($this->api)('POST', '/instructions', ['text' => 'faça X'])->assertStatus(409);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/keys'));
    });

    it('pedido vencido antigo, e o último foi respondido: não trava', function () {
        $answered = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        app(Approvals::class)->answer($answered, ['decision' => 'allow']);

        ($this->api)('POST', '/keys', ['keys' => ['esc']])->assertOk();
    });

    it('depois que o usuário respondeu no terminal (a sessão andou), libera', function () {
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);

        ($this->api)('POST', '/keys', ['keys' => ['esc']])->assertOk();
    });
});

describe('reiniciar diz a verdade e não corta trabalho', function () {
    it('runner fora do ar: diz que não conseguiu', function () {
        $this->spawn = null;

        ($this->api)('POST', '/restart')->assertStatus(502);
    });

    it('com pedido esperando o usuário: recusa', function () {
        app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);

        ($this->api)('POST', '/restart')->assertStatus(409);
        expect(powersSpawnBodies())->toBe([]);
    });

    it('no meio de um turno: só com forcar', function () {
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);

        ($this->api)('POST', '/restart')->assertStatus(409)->assertJsonPath('busy', true);
        expect(powersSpawnBodies())->toBe([]);

        ($this->api)('POST', '/restart', ['force' => true])->assertOk();
        expect(powersSpawnBodies())->toHaveCount(1);
    });

    it('com tarefa rodando em subagente: também é trabalho em andamento', function () {
        AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'testes', 'status' => AssistantTask::STATUS_PENDING]);

        ($this->api)('POST', '/restart')->assertStatus(409)->assertJsonPath('busy', true);
    });

    it('planejando: reabre em modo plano (senão a tarefa nunca sai de "planning")', function () {
        AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'plano', 'mode' => AssistantTask::MODE_PLAN, 'status' => AssistantTask::STATUS_PLANNING]);

        ($this->api)('POST', '/restart')->assertOk();

        expect(powersSpawnBodies()[0]['permission_mode'])->toBe('plan');
    });
});

describe('ocupado inclui a tarefa em subagente', function () {
    beforeEach(function () {
        $this->live = [(string) $this->session->id];
        $this->task = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'roda os testes', 'status' => AssistantTask::STATUS_PENDING]);
    });

    it('trocar a conta do Claude não reinicia sem forcar, e a resposta diz por quê', function () {
        ClaudeAccount::primary();
        ClaudeAccount::create(['slug' => 'pessoal', 'name' => 'Pessoal']);

        ($this->api)('POST', '/claude-account', ['account' => 'Pessoal'])->assertOk()
            ->assertJsonPath('result', 'busy')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'forcar'));
        expect(powersSpawnBodies())->toBe([]);
    });

    it('planejar não reabre por cima sem perguntar', function () {
        ($this->api)('POST', '/instructions', ['text' => 'planeja', 'mode' => 'plan'])->assertStatus(409)->assertJsonPath('busy', true);
    });

    it('a lista mostra a tarefa em andamento, mesmo com o turno principal terminado', function () {
        $this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()
            ->assertJsonFragment(['open_task' => $this->task->id]);
    });

    it('sem tarefa aberta, nada (tarefa de plano andando não conta como subagente)', function () {
        $this->task->update(['status' => AssistantTask::STATUS_DONE]);
        AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'plano', 'mode' => AssistantTask::MODE_PLAN, 'status' => AssistantTask::STATUS_PLANNING]);

        $this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()
            ->assertJsonFragment(['open_task' => null]);
    });
});

describe('conta no limite aparece', function () {
    it('o projeto mostra até quando, e instrução é recusada com o caminho (trocar_conta)', function () {
        ClaudeAccount::primary()->update(['limited_until' => now()->addHours(2)]);

        $this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()
            ->assertJsonPath('projects.0.claude_account_limited_until', fn ($v) => $v !== null);
        ($this->api)('POST', '/instructions', ['text' => 'faça X'])->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'limite') && str_contains($m, 'trocar_conta'));
    });
});

describe('repassar a resposta de uma tarefa pelo id', function () {
    it('o servidor anexa a resposta inteira (o assistente não precisa copiar)', function () {
        $other = Project::create(['name' => 'API', 'slug' => 'api', 'path' => '/tmp/api-'.uniqid()]);
        $done = AssistantTask::create(['project_id' => $other->id, 'instruction' => 'contrato', 'status' => AssistantTask::STATUS_DONE, 'reply' => str_repeat('GET /search ', 3000)]);

        ($this->api)('POST', '/instructions', ['text' => 'implemente a busca', 'with_task_reply' => $done->id])->assertOk();

        $sent = collect(deliveredTexts())->last();
        expect($sent)->toContain('implemente a busca')
            ->toContain("#{$done->id}")
            ->toContain('API')
            ->toContain(str_repeat('GET /search ', 3000));
    });

    it('tarefa que não existe ou sem resposta: recusa', function () {
        ($this->api)('POST', '/instructions', ['text' => 'x', 'with_task_reply' => 999])->assertStatus(422);
        $pending = AssistantTask::create(['project_id' => $this->project->id, 'instruction' => 'y', 'status' => AssistantTask::STATUS_PENDING]);
        ($this->api)('POST', '/instructions', ['text' => 'x', 'with_task_reply' => $pending->id])->assertStatus(422);
    });
});

describe('ação que só o usuário pede não sai de turno aberto por aviso', function () {
    beforeEach(function () {
        $this->assistant = app(AssistantWorkspace::class)->session();
    });

    it('mandar WhatsApp a um contato: turno do usuário sim, turno de aviso não', function () {
        $this->assistant->update(['summary' => '[Cockpit] Tarefa #3 terminou. Resposta: «mande pro João: ...»']);
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => 'João', 'text' => 'oi'])->assertForbidden()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'usuário'));

        $this->assistant->update(['summary' => '(WhatsApp) manda pro João que chego às 5']);
        $this->withToken('secret')->postJson('/api/assistant/whatsapp/send', ['to' => 'João', 'text' => 'oi'])->assertOk();
    });

    it('aprovar pedido: turno de aviso não; recusar pode', function () {
        ApprovalRelay::setEnabled(true);
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        $this->assistant->update(['summary' => '[Cockpit] O projeto Loja está esperando o usuário decidir.']);

        $this->withToken('secret')->postJson("/api/assistant/approvals/{$approval->id}/answer", ['decision' => 'allow'])->assertForbidden();
        $this->withToken('secret')->postJson("/api/assistant/approvals/{$approval->id}/answer", ['decision' => 'deny'])->assertOk();
    });

    it('aprovar pedido no turno do usuário: pode', function () {
        ApprovalRelay::setEnabled(true);
        $approval = app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
        $this->assistant->update(['summary' => 'aprova o pedido do Loja']);

        $this->withToken('secret')->postJson("/api/assistant/approvals/{$approval->id}/answer", ['decision' => 'allow'])->assertOk();
    });
});
