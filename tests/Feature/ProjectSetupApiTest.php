<?php

use App\Domain\Projects\Setup\SetupSession;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner', 'cockpit.infra.network' => 'proxy']);
    Process::fake();
    $this->runnerStatus = 'spawned';
    Http::fake(fn ($request) => str_ends_with($request->url(), '/spawn')
        ? Http::response(['status' => $this->runnerStatus, 'transcript_path' => '/tmp/t.log'])
        : Http::response(['ok' => true]));

    $this->dir = sys_get_temp_dir().'/cockpit-setup-'.uniqid();
    File::ensureDirectoryExists("{$this->dir}/src");
    file_put_contents("{$this->dir}/package.json", json_encode(['scripts' => ['dev' => 'vite'], 'devDependencies' => ['vite' => '^6']]));
    $this->project = Project::create(['name' => 'Rota', 'slug' => 'rota', 'path' => $this->dir]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

function setupApi(string $method, string $endpoint, array $data = [])
{
    return test()->withToken('secret')->json($method, "/api/setup/{$endpoint}", $data);
}

it('exige o token do Cockpit', function () {
    $this->getJson('/api/setup/status?path='.$this->dir)->assertUnauthorized();
});

it('acha o projeto pela pasta, inclusive subpasta, e mostra o detectado', function () {
    setupApi('GET', 'status', ['path' => "{$this->dir}/src"])
        ->assertOk()
        ->assertJsonPath('project.slug', 'rota')
        ->assertJsonPath('detected.node.label', 'Vite');

    setupApi('GET', 'status', ['path' => '/tmp/outra'])->assertStatus(422);
});

it('configura Node e sobrescreve a config local anterior', function () {
    file_put_contents("{$this->dir}/docker-compose.override.yml", "# antigo\n");

    setupApi('POST', 'node', ['path' => $this->dir, 'kind' => 'node', 'node' => 20, 'install' => 'npm ci', 'command' => 'npm run dev -- --host 0.0.0.0 --port 5173', 'port' => 5173])
        ->assertOk();

    expect(file_get_contents("{$this->dir}/docker-compose.override.yml"))->toContain('image: node:20-bookworm')
        ->and(file_get_contents("{$this->dir}/.env"))->toContain('COMPOSE_FILE=docker-compose.override.yml');
});

it('grava .env local e recusa arquivo que não é .env', function () {
    setupApi('POST', 'env', ['path' => $this->dir, 'file' => '.env.local', 'vars' => ['VITE_KEY' => 'abc']])->assertOk();
    setupApi('POST', 'env', ['path' => $this->dir, 'file' => 'package.json', 'vars' => ['X' => '1']])->assertStatus(422);
    setupApi('POST', 'env', ['path' => $this->dir, 'file' => '../.env', 'vars' => ['X' => '1']])->assertStatus(422);

    expect(file_get_contents("{$this->dir}/.env.local"))->toBe("VITE_KEY=abc\n");
});

it('cria banco no serviço do motor pedido e liga ao projeto', function () {
    Service::create(['type' => 'mysql', 'name' => 'mysql', 'version' => '8.4', 'container' => 'cockpit-mysql', 'credentials' => ['root_password' => 'r']]);
    Service::create(['type' => 'postgres', 'name' => 'postgres', 'version' => '16', 'container' => 'cockpit-postgres', 'credentials' => ['password' => 'p']]);

    setupApi('POST', 'database', ['path' => $this->dir, 'engine' => 'pgsql'])
        ->assertOk()
        ->assertJsonPath('service', 'postgres')
        ->assertJsonPath('host', 'cockpit-postgres')
        ->assertJsonPath('database', 'rota')
        ->assertJsonPath('laravel_env.DB_CONNECTION', 'pgsql');

    expect($this->project->services()->pluck('name')->all())->toBe(['postgres']);
});

it('sem serviço de banco, manda instalar um', function () {
    setupApi('POST', 'database', ['path' => $this->dir])
        ->assertStatus(422)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'instalar_servico'));
});

it('abre o terminal com o prompt de configuração', function () {
    app(SetupSession::class)->start($this->project, 'Erro X');

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/spawn')
        && str_contains($request['initial_prompt'], 'http://rota.localhost')
        && str_contains($request['initial_prompt'], 'Erro X')
        && ! str_contains($request['initial_prompt'], "\n"));
    expect($this->project->agentSessions()->count())->toBe(1);
});

it('sessão já viva recebe o prompt digitado', function () {
    $this->runnerStatus = 'already_running';
    $this->project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

    app(SetupSession::class)->start($this->project);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/input') && str_contains($request['data'], 'MCP cockpit'));
});

it('prompt de criação leva descrição, serviços escolhidos e GitHub', function () {
    $pg = Service::create(['type' => 'postgres', 'name' => 'postgres', 'version' => '16', 'container' => 'cockpit-postgres', 'credentials' => ['password' => 'p']]);

    $session = app(SetupSession::class)->create($this->project, "Loja em Angular\ncom FastAPI", [$pg], ['owner' => 'acme', 'private' => true]);

    expect($session->permission_mode)->toBe('acceptEdits');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/spawn')
        && str_contains($request['initial_prompt'], '«Loja em Angular com FastAPI»')
        && str_contains($request['initial_prompt'], 'postgres (PostgreSQL)')
        && str_contains($request['initial_prompt'], 'gh repo create acme/rota --private --source . --push')
        && ! str_contains($request['initial_prompt'], "\n"));
});
