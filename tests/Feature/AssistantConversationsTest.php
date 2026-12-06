<?php

use App\Domain\Agents\Approvals;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// O assistente lista as conversas da pasta de um projeto e troca de
// conversa (ou começa outra), pelo mesmo caminho da tela: grava na linha e
// reabre o `claude` nela. A lista vem curta (8, título de 60) pra gastar
// pouco contexto; trocar aceita o começo do id que a lista mostra.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->current = 'aaaaaaaa-1111-4111-8111-111111111111';
    $this->list = [
        ['id' => $this->current, 'title' => 'Corrige o login', 'modified' => 1_700_000_300_000],
        ['id' => 'bbbbbbbb-2222-4222-8222-222222222222', 'title' => str_repeat('x', 80), 'modified' => 1_700_000_200_000],
        ['id' => 'bbbbbbbb-3333-4333-8333-333333333333', 'title' => 'Pix', 'modified' => 1_700_000_100_000],
    ];
    $this->conversations = fn () => Http::response(['conversations' => $this->list]);
    Http::fake(fn (Request $r) => match (true) {
        str_contains($r->url(), '/conversations') => ($this->conversations)($r),
        str_ends_with($r->url(), '/spawn') => Http::response(['status' => 'spawned', 'ui' => 'chat']),
        default => Http::response(['live' => []]),
    });

    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->session = $this->project->agentSessions()->create([
        'status' => AgentSession::STATUS_IDLE, 'claude_session_id' => $this->current, 'context_tokens' => 5000, 'last_message' => 'oi',
    ]);
});

function conversationApi($test, string $method, string $uri, array $data = [])
{
    return $test->withToken('secret')->json($method, "/api/assistant/projects/{$test->project->id}{$uri}", $data);
}

function spawnedWith(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/spawn'))
        ->map(fn (Request $r) => $r['resume_session_id'])->values()->all();
}

it('lista as conversas da pasta, marcando a atual e cortando o título', function () {
    conversationApi($this, 'GET', '/conversations')->assertOk()->assertExactJson(['conversations' => [
        ['id' => $this->current, 'title' => 'Corrige o login', 'modified' => 1_700_000_300_000, 'current' => true],
        ['id' => 'bbbbbbbb-2222-4222-8222-222222222222', 'title' => str_repeat('x', 59).'…', 'modified' => 1_700_000_200_000, 'current' => false],
        ['id' => 'bbbbbbbb-3333-4333-8333-333333333333', 'title' => 'Pix', 'modified' => 1_700_000_100_000, 'current' => false],
    ]]);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/conversations') && $r['path'] === $this->project->path);
});

it('lista no máximo 8', function () {
    $this->list = collect(range(1, 12))->map(fn ($i) => ['id' => sprintf('%08d-0000-4000-8000-000000000000', $i), 'title' => "c{$i}", 'modified' => $i])->all();

    expect(conversationApi($this, 'GET', '/conversations')->json('conversations'))->toHaveCount(8);
});

it('runner fora: 502', function () {
    $this->conversations = fn () => throw new ConnectionException('fora');

    conversationApi($this, 'GET', '/conversations')->assertStatus(502);
});

it('troca pelo id inteiro: grava na linha e reabre o claude nela', function () {
    conversationApi($this, 'POST', '/conversation', ['id' => 'bbbbbbbb-3333-4333-8333-333333333333'])->assertOk()
        ->assertJsonPath('message', 'Loja agora na conversa "Pix".');

    $session = $this->session->fresh();
    expect($session->claude_session_id)->toBe('bbbbbbbb-3333-4333-8333-333333333333')
        ->and($session->context_tokens)->toBeNull()
        ->and($session->last_message)->toBeNull()
        ->and(spawnedWith())->toBe(['bbbbbbbb-3333-4333-8333-333333333333']);
});

it('troca pelo começo do id que a lista mostra', function () {
    conversationApi($this, 'POST', '/conversation', ['id' => 'bbbbbbbb-3'])->assertOk();

    expect(spawnedWith())->toBe(['bbbbbbbb-3333-4333-8333-333333333333']);
});

it('"nova" começa outra conversa', function () {
    conversationApi($this, 'POST', '/conversation', ['id' => 'nova'])->assertOk()->assertJsonPath('message', 'Loja numa conversa nova.');

    expect($this->session->fresh()->claude_session_id)->toBeNull()
        ->and(spawnedWith())->toBe([null]);
});

it('a conversa que já está aberta: não reabre', function () {
    conversationApi($this, 'POST', '/conversation', ['id' => 'aaaaaaaa'])->assertOk()->assertJsonPath('message', 'Loja já está nessa conversa.');

    expect(spawnedWith())->toBe([]);
});

it('id que não está na lista, ambíguo ou curto: 422 e nada muda', function (string $id, string $message) {
    conversationApi($this, 'POST', '/conversation', ['id' => $id])->assertStatus(422)->assertJsonPath('message', $message);

    expect($this->session->fresh()->claude_session_id)->toBe($this->current)
        ->and(spawnedWith())->toBe([]);
})->with([
    'inexistente' => ['cccccccc', 'Conversa não encontrada no Loja: veja a lista (chat conversas).'],
    'ambíguo' => ['bbbbbbbb', 'Mais de uma conversa começa com bbbbbbbb: use mais caracteres do id.'],
    'curto' => ['bbbb', 'Diga o id da conversa (8+ caracteres, da lista) ou "nova".'],
    'caminho' => ['../../etc', 'Diga o id da conversa (8+ caracteres, da lista) ou "nova".'],
]);

it('trocar: guardas do reiniciar', function () {
    $this->session->update(['status' => AgentSession::STATUS_RUNNING]);
    conversationApi($this, 'POST', '/conversation', ['id' => 'nova'])->assertStatus(409)->assertJsonPath('busy', true);

    app(Approvals::class)->create($this->project, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
    conversationApi($this, 'POST', '/conversation', ['id' => 'nova', 'force' => true])->assertStatus(409);

    expect(spawnedWith())->toBe([])->and($this->session->fresh()->claude_session_id)->toBe($this->current);
});

it('trabalhando, com forcar: troca', function () {
    $this->session->update(['status' => AgentSession::STATUS_RUNNING]);

    conversationApi($this, 'POST', '/conversation', ['id' => 'nova', 'force' => true])->assertOk();
});
