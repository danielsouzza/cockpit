<?php

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Modo da sessão (padrão, editar, plano, auto). No chat não há rodapé do
// terminal: o assistente lê e troca o modo pela API, e o Cockpit guarda o
// modo em vigor para o reiniciar e as reaberturas voltarem nele.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->project = Project::create(['name' => 'Mentor Front', 'slug' => 'mentor-front', 'path' => '/tmp/mentor-front-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    // Resposta do runner a POST /sessions/:id/mode (null = sessão em terminal: 409).
    $this->runnerMode = 'plan';
    $this->screenMode = 'auto';
    $this->runnerDown = false;
    $this->modeFails = false; // só o /mode responde 500
    $this->spawnFails = false;
    Http::fake(function (Request $request) {
        $url = $request->url();

        return match (true) {
            $this->runnerDown => Http::response(['message' => 'boom'], 500),
            $this->modeFails && str_ends_with($url, '/mode') => Http::response(['message' => 'CLI recusou'], 500),
            $this->spawnFails && str_ends_with($url, '/spawn') => Http::response(['message' => 'PATH_BUSY'], 409),
            str_ends_with($url, '/mode') => $this->runnerMode === null
                ? Http::response(['message' => 'Sessão em terminal.'], 409)
                : Http::response(['ok' => true, 'mode' => $this->runnerMode]),
            str_ends_with($url, '/screen') => Http::response(['live' => true, 'screen' => 'Modo: auto', 'mode' => $this->screenMode]),
            str_ends_with($url, '/input') => Http::response(['ok' => true]),
            str_ends_with($url, '/sessions') => Http::response(['live' => [(string) $this->session->id]]),
            str_contains($url, '/accounts/') => Http::response(['logged_in' => true]),
            default => Http::response(['status' => 'spawned']),
        };
    });
});

function modeApi($test, string $method, array $data = [])
{
    return $test->withToken('secret')->json($method, "/api/assistant/projects/{$test->project->id}/mode", $data);
}

function spawnRequests(): array
{
    return Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/spawn'))->map(fn ($pair) => $pair[0]->data())->values()->all();
}

describe('runner avisa a troca de modo', function () {
    it('grava o modo em vigor', function () {
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/mode", ['mode' => 'plan'])->assertOk();

        expect($this->session->fresh()->permission_mode)->toBe('plan');
    });

    it('recusa modo desconhecido e sem token', function () {
        $this->withToken('secret')->postJson("/api/agent-sessions/{$this->session->id}/mode", ['mode' => 'turbo'])->assertStatus(422);
        $this->withoutToken()->postJson("/api/agent-sessions/{$this->session->id}/mode", ['mode' => 'plan'])->assertUnauthorized();

        expect($this->session->fresh()->permission_mode)->toBeNull();
    });
});

describe('reabrir com modo', function () {
    it('o modo de uma tarefa (plano/auto) vale só para aquele processo, sem gravar', function () {
        app(DispatchSessionService::class)->deliver($this->session, 'executa', restart: true, permissionMode: 'auto');

        expect($this->session->fresh()->permission_mode)->toBeNull()
            ->and(spawnRequests()[0]['permission_mode'])->toBe('auto');
    });

    it('abrir sem modo não mexe no guardado, e o reiniciar volta nele', function () {
        $this->session->update(['permission_mode' => 'plan']);

        $this->withToken('secret')->postJson("/api/assistant/projects/{$this->project->id}/restart")->assertOk();

        expect($this->session->fresh()->permission_mode)->toBe('plan')
            ->and(spawnRequests()[0]['permission_mode'])->toBe('plan');
    });
});

describe('modo pelo assistente', function () {
    it('lê o modo em vigor do processo; sem processo, o guardado', function () {
        modeApi($this, 'GET')->assertOk()->assertJsonPath('mode', 'auto')->assertJsonPath('live', true);

        $this->screenMode = null;
        $this->session->update(['permission_mode' => 'plan']);
        modeApi($this, 'GET')->assertOk()->assertJsonPath('mode', 'plan')->assertJsonPath('live', false);

        $this->session->update(['permission_mode' => null]);
        modeApi($this, 'GET')->assertOk()->assertJsonPath('mode', 'default');
    });

    it('a tela do projeto traz o modo', function () {
        $this->withToken('secret')->getJson("/api/assistant/projects/{$this->project->id}/screen")->assertOk()->assertJsonPath('mode', 'auto');
    });

    it('chat: troca na hora pelo runner e guarda o modo que ficou valendo', function () {
        $this->runnerMode = 'plan';

        modeApi($this, 'POST', ['mode' => 'plan'])->assertOk()->assertJsonPath('mode', 'plan')->assertJsonPath('restarted', false);

        expect($this->session->fresh()->permission_mode)->toBe('plan')
            ->and(spawnRequests())->toBe([]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/sessions/{$this->session->id}/mode") && $r['mode'] === 'plan');
    });

    it('guarda o modo que o CLI de fato aplicou, não o pedido', function () {
        $this->runnerMode = 'default';

        modeApi($this, 'POST', ['mode' => 'auto'])->assertOk()->assertJsonPath('mode', 'default');

        expect($this->session->fresh()->permission_mode)->toBe('default');
    });

    it('terminal: reabre naquele modo, continuando a conversa', function () {
        $this->runnerMode = null;

        modeApi($this, 'POST', ['mode' => 'auto'])->assertOk()->assertJsonPath('mode', 'auto')->assertJsonPath('restarted', true);

        expect($this->session->fresh()->permission_mode)->toBe('auto')
            ->and(spawnRequests()[0])->toMatchArray(['permission_mode' => 'auto', 'restart' => true]);
    });

    it('terminal trabalhando: só reabre com forcar', function () {
        $this->runnerMode = null;
        $this->session->update(['status' => AgentSession::STATUS_RUNNING]);

        modeApi($this, 'POST', ['mode' => 'auto'])->assertStatus(409);
        expect(spawnRequests())->toBe([]);

        modeApi($this, 'POST', ['mode' => 'auto', 'force' => true])->assertOk()->assertJsonPath('restarted', true);
    });

    it('terminal com tarefa rodando em subagente (turno principal já terminou): também só com forcar', function () {
        $this->runnerMode = null;
        $this->session->update(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
        AssistantTask::create(['project_id' => $this->session->project_id, 'instruction' => 'roda os testes', 'status' => AssistantTask::STATUS_PENDING]);

        modeApi($this, 'POST', ['mode' => 'auto'])->assertStatus(409);
        expect(spawnRequests())->toBe([]);
    });

    it('tarefa já concluída não conta como trabalho', function () {
        $this->runnerMode = null;
        $this->session->update(['status' => AgentSession::STATUS_AWAITING_REVIEW]);
        AssistantTask::create(['project_id' => $this->session->project_id, 'instruction' => 'feita', 'status' => AssistantTask::STATUS_DONE]);

        modeApi($this, 'POST', ['mode' => 'auto'])->assertOk()->assertJsonPath('restarted', true);
    });

    it('terminal esperando o usuário (menu do terminal): também só com forcar', function () {
        $this->runnerMode = null;
        $this->session->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);

        modeApi($this, 'POST', ['mode' => 'auto'])->assertStatus(409);
    });

    it('com pedido esperando o usuário, não troca', function () {
        app(Approvals::class)->create($this->project, 'plan', 'ExitPlanMode', ['tool_input' => ['plan' => 'x']]);

        modeApi($this, 'POST', ['mode' => 'auto'])->assertStatus(409);

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/mode'));
    });

    it('só os modos que o assistente pode pôr', function () {
        modeApi($this, 'POST', ['mode' => 'bypassPermissions'])->assertStatus(422);
        modeApi($this, 'POST', [])->assertStatus(422);

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/mode'));
    });

    it('chat que recusa a troca: erro do runner, sem reabrir como se fosse terminal', function () {
        $this->modeFails = true;

        modeApi($this, 'POST', ['mode' => 'plan'])->assertStatus(502)->assertJsonPath('message', 'CLI recusou');

        expect(spawnRequests())->toBe([])->and($this->session->fresh()->permission_mode)->toBeNull();
    });

    it('terminal que não reabre: diz, sem guardar o modo', function () {
        $this->runnerMode = null;
        $this->spawnFails = true;

        modeApi($this, 'POST', ['mode' => 'auto'])->assertStatus(502);

        expect($this->session->fresh()->permission_mode)->toBeNull();
    });

    it('runner fora do ar: diz, sem fingir que trocou', function () {
        $this->runnerDown = true;

        modeApi($this, 'POST', ['mode' => 'plan'])->assertStatus(502);

        expect($this->session->fresh()->permission_mode)->toBeNull();
    });
});

it('a persona anterior (v2), sem edição, vira a nova, que manda conferir o modo com a ferramenta', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    mkdir($dir);
    $old = str_replace('{{name}}', AssistantWorkspace::name(), file_get_contents(resource_path('assistant/CLAUDE.v5.md')));
    file_put_contents("{$dir}/CLAUDE.md", $old);

    app(AssistantWorkspace::class)->writePersonaIn($dir);

    expect(file_get_contents("{$dir}/CLAUDE.md"))->toContain('`modo`')->not->toBe($old)
        ->and(file_get_contents("{$dir}/CLAUDE.md.bak"))->toBe($old);
});
