<?php

use App\Models\AgentSession;
use App\Models\Integration;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

// Configurações → "Sincronizar com o gh do Mac": o Laravel pede as contas
// ao ajudante do host (bin/cockpit-awake, pasta ~/.cockpit/github/sync) e
// conecta cada uma. Aqui o ajudante é a função que responde no Sleep.

beforeEach(function () {
    config([
        'cockpit.hook_token' => 'secret',
        'cockpit.agent_runner_url' => 'http://runner',
        'cockpit.github_token_dir' => $this->tokenDir = sys_get_temp_dir().'/gh-sync-'.uniqid(),
    ]);
    $this->sync = "{$this->tokenDir}/sync";
    $this->logins = ['tok-pessoal' => 'pessoal', 'tok-empresa' => 'empresa', 'tok-pessoal-novo' => 'pessoal'];
    $this->live = [];
    $this->busy = [];
    Process::fake(fn () => Process::result(''));
    Http::fake(function ($request) {
        $url = $request->url();
        $token = substr($request->header('Authorization')[0] ?? '', 7);

        return match (true) {
            str_ends_with($url, '/sessions') => Http::response(['live' => $this->live]),
            str_starts_with($url, 'http://runner') => Http::response(['status' => 'spawned']),
            $url === 'https://api.github.com/user' => isset($this->logins[$token])
                ? Http::response(['login' => $this->logins[$token]])
                : Http::response(['message' => 'Bad credentials'], 401),
            // Só a empresa enxerga empresa/api.
            str_starts_with($url, 'https://api.github.com/repos/empresa/api') => $token === 'tok-empresa'
                ? Http::response(['full_name' => 'empresa/api'])
                : Http::response(['message' => 'Not Found'], 404),
            default => Http::response([]),
        };
    });

    // O ajudante: com o pedido, responde accounts.json e depois o status.
    $this->reply = null;
    $this->polls = 0;
    Sleep::fake();
    Sleep::whenFakingSleep(function () {
        $this->polls++;
        if ($this->reply && file_exists("{$this->sync}/request")) {
            ($this->reply)();
            unlink("{$this->sync}/request");
        }
    });
});

afterEach(fn () => File::deleteDirectory($this->tokenDir));

function ghReplies($test, array $accounts): void
{
    $test->reply = function () use ($test, $accounts) {
        $hosts = ['github.com' => array_map(fn ($t, $l) => ['login' => $l, 'token' => $t, 'active' => false, 'state' => 'success'], $accounts, array_keys($accounts))];
        File::put("{$test->sync}/accounts.json", json_encode(['hosts' => $hosts]));
        File::put("{$test->sync}/status", "ok\n");
    };
}

function syncGitHub($test)
{
    return $test->postJson(route('settings.github.sync'));
}

it('conecta as contas do gh: nova com o nome do login, a que já existe só troca o token', function () {
    $old = Integration::create(['driver' => 'github', 'name' => 'Minha', 'credentials' => 'tok-pessoal', 'external_user_id' => 'pessoal']);
    ghReplies($this, ['pessoal' => 'tok-pessoal-novo', 'empresa' => 'tok-empresa']);

    syncGitHub($this)->assertOk()->assertJson(['added' => ['empresa'], 'updated' => ['pessoal'], 'unchanged' => [], 'failed' => []]);

    expect($old->fresh())->name->toBe('Minha')->credentials->toBe('tok-pessoal-novo')
        ->and(Integration::where('external_user_id', 'empresa')->first())->name->toBe('GitHub @empresa')->credentials->toBe('tok-empresa');
});

it('conta igual não chama o GitHub; token recusado fica de fora, com o motivo', function () {
    Integration::create(['driver' => 'github', 'name' => 'Minha', 'credentials' => 'tok-pessoal', 'external_user_id' => 'pessoal']);
    ghReplies($this, ['pessoal' => 'tok-pessoal', 'velha' => 'tok-revogado']);

    $response = syncGitHub($this)->assertOk()->assertJson(['added' => [], 'updated' => [], 'unchanged' => ['pessoal']]);

    expect($response->json('failed'))->toHaveKey('velha')
        ->and(Integration::where('driver', 'github')->count())->toBe(1);
    Http::assertNotSent(fn ($r) => $r->url() === 'https://api.github.com/user' && $r->header('Authorization')[0] === 'Bearer tok-pessoal');
});

it('apaga o accounts.json (tem os tokens) logo depois de ler, e o pedido antigo', function () {
    File::ensureDirectoryExists($this->sync);
    File::put("{$this->sync}/status", "erro: de outra vez\n");
    ghReplies($this, ['pessoal' => 'tok-pessoal']);

    syncGitHub($this)->assertOk();

    expect(file_exists("{$this->sync}/accounts.json"))->toBeFalse()
        ->and(file_exists("{$this->sync}/status"))->toBeFalse()
        ->and(file_exists("{$this->sync}/request"))->toBeFalse();
});

it('ajudante fora do ar: diz como instalar e não deixa o pedido pendurado', function () {
    syncGitHub($this)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'bin/cockpit awake install'));

    expect(file_exists("{$this->sync}/request"))->toBeFalse()
        ->and($this->polls)->toBeGreaterThan(10);
});

it('gh do Mac com erro: repassa a mensagem', function () {
    $this->reply = fn () => File::put("{$this->sync}/status", "erro: not logged in \n");

    syncGitHub($this)->assertStatus(422)->assertJsonPath('message', 'O gh do Mac respondeu: not logged in');
});

it('gh sem conta do github.com: avisa', function () {
    $this->reply = function () {
        File::put("{$this->sync}/accounts.json", json_encode(['hosts' => ['ghe.empresa.com' => [['login' => 'x', 'token' => 'y']]]]));
        File::put("{$this->sync}/status", "ok\n");
    };

    syncGitHub($this)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'gh auth login'));
});

it('conta nova ou trocada reabre os claude parados, não o que está respondendo nem o do assistente', function () {
    $idle = Project::create(['name' => 'Parado', 'slug' => 'parado', 'path' => '/tmp/p-'.uniqid()])
        ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $running = Project::create(['name' => 'Rodando', 'slug' => 'rodando', 'path' => '/tmp/r-'.uniqid()])
        ->agentSessions()->create(['status' => AgentSession::STATUS_RUNNING]);
    $assistant = Project::create(['name' => 'Assistente', 'slug' => 'assistente', 'path' => '/tmp/a-'.uniqid(), 'kind' => Project::KIND_ASSISTANT])
        ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $this->live = [(string) $idle->id, (string) $running->id, (string) $assistant->id];
    ghReplies($this, ['pessoal' => 'tok-pessoal']);

    syncGitHub($this)->assertOk()->assertJsonPath('restarted', 1);

    Http::assertSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$idle->id}/spawn") && $r['restart'] === true);
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$running->id}/spawn"));
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), "/sessions/{$assistant->id}/spawn"));
});

it('nada mudou: não reabre ninguém', function () {
    Integration::create(['driver' => 'github', 'name' => 'Minha', 'credentials' => 'tok-pessoal', 'external_user_id' => 'pessoal']);
    $idle = Project::create(['name' => 'Parado', 'slug' => 'parado', 'path' => '/tmp/p-'.uniqid()])
        ->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $this->live = [(string) $idle->id];
    ghReplies($this, ['pessoal' => 'tok-pessoal']);

    syncGitHub($this)->assertOk()->assertJsonPath('restarted', 0);

    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/spawn'));
});

it('diz quais projetos passaram para outra conta', function () {
    $empresa = Integration::create(['driver' => 'github', 'name' => 'Empresa', 'credentials' => 'tok-empresa', 'external_user_id' => 'empresa']);
    Project::create(['name' => 'Já era', 'slug' => 'ja-era', 'path' => '/tmp/ja-'.uniqid(), 'github_integration_id' => $empresa->id]);
    $api = Project::create(['name' => 'Api', 'slug' => 'api', 'path' => '/tmp/api-'.uniqid()]);
    Process::fake(fn ($p) => Process::result($p->path === $api->path ? "git@github.com:empresa/api.git\n" : ''));
    $pessoal = Integration::create(['driver' => 'github', 'name' => 'Pessoal', 'credentials' => 'tok-pessoal', 'external_user_id' => 'pessoal']);
    Setting::put(Integration::GITHUB_DEFAULT_SETTING, $pessoal->id);
    ghReplies($this, ['pessoal' => 'tok-pessoal-novo', 'empresa' => 'tok-empresa']);

    syncGitHub($this)->assertOk()->assertJsonPath('pinned', [['project' => 'Api', 'account' => 'Empresa']]);
});
