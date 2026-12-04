<?php

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

// Gasto e estabilidade do assistente, a partir do uso real (01–04/12):
// ele agendava checagens por cron (um turno inteiro a cada 4 min), gastava
// um turno a mais por ToolSearch pra carregar as próprias ferramentas, o
// broadcast passava do limite do Reverb (a tela parava de atualizar) e o
// SQLite travava com escritas simultâneas (aviso perdido).
beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-assistant-'.uniqid();
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.assistant.dir' => $this->dir]);
    Process::fake();
    Sleep::fake();
    Http::fake(fn (Request $r) => Http::response(str_ends_with($r->url(), '/sessions') ? ['live' => []] : ['status' => 'spawned', 'logged_in' => true, 'ok' => true]));
    $this->project = Project::create(['name' => 'Tech Rios', 'slug' => 'tech-rios', 'path' => '/tmp/techrios-'.uniqid()]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function stabilitySpawnContext(): ?array
{
    return collect(Http::recorded())->map(fn ($p) => $p[0])->first(fn (Request $r) => str_ends_with($r->url(), '/spawn'))?->data()['context'] ?? null;
}

describe('o assistente não se acorda sozinho', function () {
    it('sem cron e sem subagente: cada disparo seria um turno inteiro relendo a conversa', function () {
        app(AssistantWorkspace::class)->ensure();
        $deny = json_decode(file_get_contents($this->dir.'/.claude/settings.json'), true)['permissions']['deny'];

        expect($deny)->toContain('Agent', 'Task', 'CronCreate', 'CronList', 'CronDelete');
    });
});

describe('ferramentas carregadas na abertura', function () {
    it('assistente: sem ToolSearch (as ferramentas dele vão no prefixo em cache)', function () {
        app(DispatchSessionService::class)->ensureSpawned(app(AssistantWorkspace::class)->session());

        expect(stabilitySpawnContext()['tool_search'])->toBeFalse();
    });

    it('projeto: como o Claude Code decidir', function () {
        $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        app(DispatchSessionService::class)->ensureSpawned($session);

        expect(stabilitySpawnContext())->not->toHaveKey('tool_search');
    });
});

describe('broadcast cabe no Reverb', function () {
    it('o limite do servidor comporta resposta, plano e lista de arquivos grandes', function () {
        $assistant = app(AssistantWorkspace::class)->session();
        $assistant->update(['summary' => str_repeat('é', 5000), 'files_changed' => array_map(fn ($i) => "app/Arquivo{$i}.php", range(1, 2000))]);
        $reply = str_repeat('Ação concluída. ', 3000);
        $step = ['tool' => 'mcp__projects__get_task', 'input' => ['id' => 1], 'narration' => str_repeat('ã', 20000), 'thinking' => str_repeat('ç', 20000)];

        $data = (new AgentSessionUpdated($assistant->fresh('project'), $reply, $step, 'Stop'))->broadcastWith();
        // O cliente Pusher codifica duas vezes: o evento vira string dentro do corpo.
        $body = json_encode(['name' => 'agent-session.updated', 'data' => json_encode($data), 'channels' => ['projects']]);

        expect(strlen($body))->toBeLessThan((int) config('reverb.servers.reverb.max_request_size'))
            ->and($data['last_message'])->toBe($reply)
            ->and(mb_strlen($data['step']['narration']))->toBeLessThanOrEqual(AgentSessionUpdated::STEP_TEXT + 1)
            ->and(mb_strlen($data['step']['thinking']))->toBeLessThanOrEqual(AgentSessionUpdated::STEP_TEXT + 1)
            ->and($data['agent_session']['files_changed'])->toHaveCount(200)
            ->and($data['agent_session']['files_count'])->toBe(2000);
    });

    it('lista pequena vai inteira', function () {
        $session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING, 'files_changed' => ['a.php', 'b.php']]);

        $data = (new AgentSessionUpdated($session->fresh('project')))->broadcastWith();

        expect($data['agent_session']['files_changed'])->toBe(['a.php', 'b.php'])
            ->and($data['agent_session']['files_count'])->toBe(2);
    });
});

describe('arquivos alterados não crescem pra sempre', function () {
    beforeEach(function () {
        $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING, 'claude_session_id' => 'abc', 'files_changed' => ['velho/a.php', 'velho/b.php']]);
        $this->event = fn (array $body) => $this->withToken('secret')->postJson('/api/agent-events', ['project_path' => $this->project->path, 'session_id' => 'abc', ...$body])->assertCreated();
    });

    it('no meio do turno, cada arquivo tocado soma', function () {
        ($this->event)(['status' => 'running', 'hook_event' => 'PostToolUse', 'files_changed' => ['novo.php']]);

        expect($this->session->fresh()->files_changed)->toBe(['velho/a.php', 'velho/b.php', 'novo.php']);
    });

    it('no fim do turno, vale o git status (o que está alterado agora)', function () {
        ($this->event)(['status' => 'awaiting_review', 'hook_event' => 'Stop', 'files_changed' => ['novo.php']]);

        expect($this->session->fresh()->files_changed)->toBe(['novo.php']);
    });

    it('fim do turno com tudo commitado zera a lista', function () {
        ($this->event)(['status' => 'awaiting_review', 'hook_event' => 'Stop', 'files_changed' => []]);

        expect($this->session->fresh()->files_changed)->toBe([]);
    });

    it('fim do turno fora de repositório git (sem lista) mantém o que havia', function () {
        ($this->event)(['status' => 'awaiting_review', 'hook_event' => 'Stop']);

        expect($this->session->fresh()->files_changed)->toBe(['velho/a.php', 'velho/b.php']);
    });
});

describe('SQLite espera em vez de falhar', function () {
    it('escrita concorrente espera até 5 s pelo lock', function () {
        expect(config('database.connections.sqlite.busy_timeout'))->toBe(5000);
    });
});
