<?php

use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Trocar de conversa na mesma pasta (ou começar outra): o Cockpit grava a
// conversa escolhida na linha da sessão antes de reabrir o `claude` nela.
// Sem isso, qualquer reabertura antes do primeiro prompt (troca de conta,
// plano aprovado, "Iniciar") voltava pra conversa antiga.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->spawn = fn () => Http::response(['status' => 'spawned', 'ui' => 'chat']);
    Http::fake(fn (Request $r) => str_ends_with($r->url(), '/spawn') ? ($this->spawn)($r) : Http::response(['ok' => true]));

    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create([
        'status' => AgentSession::STATUS_IDLE,
        'claude_session_id' => 'aaaaaaaa-1111-4111-8111-111111111111',
        'context_tokens' => 120000,
        'last_message' => 'resposta da conversa antiga',
    ]);
    $this->other = 'bbbbbbbb-2222-4222-8222-222222222222';
});

function conversationSpawns(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))
        ->map(fn (Request $r) => ['url' => $r->url(), ...$r->data()])->values()->all();
}

it('volta numa conversa anterior: grava na linha e reabre o claude nela', function () {
    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => $this->other])
        ->assertOk()->assertExactJson(['ok' => true]);

    $session = $this->session->fresh();
    expect($session->claude_session_id)->toBe($this->other)
        ->and($session->context_tokens)->toBeNull()
        ->and($session->last_message)->toBeNull()
        ->and(conversationSpawns())->toHaveCount(1)
        ->and(conversationSpawns()[0]['url'])->toBe("http://runner/sessions/{$this->session->id}/spawn")
        ->and(conversationSpawns()[0]['resume_session_id'])->toBe($this->other)
        ->and(conversationSpawns()[0]['restart'])->toBeTrue();
});

it('conversa nova: a linha fica sem conversa e o claude reabre do zero', function () {
    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => null])->assertOk();

    expect($this->session->fresh()->claude_session_id)->toBeNull()
        ->and(conversationSpawns()[0]['resume_session_id'])->toBeNull()
        ->and(conversationSpawns()[0]['restart'])->toBeTrue();
});

it('conversa nova: o primeiro prompt grava o id novo na mesma linha, sem linha sobrando', function () {
    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => null])->assertOk();

    $this->withToken('secret')->postJson('/api/agent-events', [
        'project_path' => $this->project->path, 'session_id' => $this->other, 'status' => 'running',
    ])->assertCreated();

    expect($this->project->agentSessions()->count())->toBe(1)
        ->and($this->session->fresh()->claude_session_id)->toBe($this->other);
});

it('projeto que nunca abriu o claude: cria a linha e sobe na conversa escolhida', function () {
    $this->session->delete();

    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => $this->other])->assertOk();

    $session = $this->project->agentSessions()->sole();
    expect($session->claude_session_id)->toBe($this->other)
        ->and($session->status)->toBe(AgentSession::STATUS_IDLE)
        ->and(conversationSpawns()[0]['url'])->toBe("http://runner/sessions/{$session->id}/spawn");
});

it('na frente, mexe só na linha da frente', function () {
    $front = Project::create(['name' => 'Loja — pix', 'slug' => 'loja-pix', 'path' => '/tmp/loja-pix-'.uniqid(), 'parent_project_id' => $this->project->id, 'branch' => 'feature/pix', 'is_worktree' => true]);
    $frontSession = $front->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_session_id' => 'cccccccc-3333-4333-8333-333333333333']);

    $this->postJson(route('sessions.conversation', $front), ['claude_session_id' => null])->assertOk();

    expect($frontSession->fresh()->claude_session_id)->toBeNull()
        ->and($this->session->fresh()->claude_session_id)->toBe('aaaaaaaa-1111-4111-8111-111111111111')
        ->and(conversationSpawns()[0]['url'])->toBe("http://runner/sessions/{$frontSession->id}/spawn");
});

it('usa a linha mais recente da pasta', function () {
    $newer = $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE, 'claude_session_id' => 'dddddddd-4444-4444-8444-444444444444']);

    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => $this->other])->assertOk();

    expect($newer->fresh()->claude_session_id)->toBe($this->other)
        ->and($this->session->fresh()->claude_session_id)->toBe('aaaaaaaa-1111-4111-8111-111111111111');
});

it('id que não é de conversa: 422, nada muda e o claude não reabre', function (mixed $id) {
    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => $id])
        ->assertStatus(422)->assertExactJson(['message' => 'Conversa inválida.']);

    expect($this->session->fresh()->claude_session_id)->toBe('aaaaaaaa-1111-4111-8111-111111111111')
        ->and($this->session->fresh()->context_tokens)->toBe(120000)
        ->and(conversationSpawns())->toBe([]);
})->with([
    'caminho' => '../../etc/passwd',
    'texto' => 'conversa-antiga',
    'uuid com sobra' => 'bbbbbbbb-2222-4222-8222-222222222222/../x',
    'caminho antes do uuid' => '../bbbbbbbb-2222-4222-8222-222222222222',
    'uuid curto' => 'bbbbbbbb-2222-4222-8222-22222222222',
    'número' => 42,
]);

it('sem o campo: 422 (conversa nova é null dito, não ausência)', function () {
    $this->postJson(route('sessions.conversation', $this->project), [])->assertStatus(422)->assertExactJson(['message' => 'Conversa inválida.']);

    expect(conversationSpawns())->toBe([]);
});

it('runner recusou: 409 com o motivo, e a conversa escolhida fica gravada pro próximo Iniciar', function () {
    $this->spawn = fn () => Http::response(['message' => 'Pasta ocupada'], 409);

    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => $this->other])
        ->assertStatus(409)->assertJson(['message' => 'Não foi possível abrir a conversa agora.']);

    expect($this->session->fresh()->claude_session_id)->toBe($this->other);
});

it('runner fora do ar: 409 também', function () {
    $this->spawn = fn () => throw new ConnectionException('fora');

    $this->postJson(route('sessions.conversation', $this->project), ['claude_session_id' => null])
        ->assertStatus(409)->assertJson(['message' => 'Não foi possível abrir a conversa agora.']);

    expect($this->session->fresh()->claude_session_id)->toBeNull();
});
