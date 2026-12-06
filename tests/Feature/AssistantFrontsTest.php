<?php

use App\Domain\Agents\Approvals;
use App\Domain\Projects\Services\FrontService;
use App\Domain\Projects\Services\MonorepoService;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// O assistente cria e encerra frentes e fecha o chat de um projeto, pela API
// do Cockpit (token dos hooks). Frente = o mesmo FrontService da tela; as
// guardas são as do reiniciar: pedido do usuário pendente e projeto
// trabalhando (sem forcar) recusam.
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Process::fake();
    $this->stopResponse = fn () => Http::response(['was_live' => true]);
    Http::fake(fn (Request $r) => str_ends_with($r->url(), '/stop') ? ($this->stopResponse)($r) : Http::response(['live' => []]));

    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->front = Project::create(['name' => 'Loja — pix', 'slug' => 'loja-pix', 'path' => '/tmp/loja-pix-'.uniqid(), 'parent_project_id' => $this->project->id, 'branch' => 'feature/pix', 'is_worktree' => true]);
    $this->frontSession = $this->front->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $this->fronts = $this->mock(FrontService::class);
});

function frontApi($test, string $method, Project $project, string $uri, array $data = [])
{
    return $test->withToken('secret')->json($method, "/api/assistant/projects/{$project->id}{$uri}", $data);
}

function runnerStops(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0]->url())->filter(fn ($url) => str_ends_with($url, '/stop'))->values()->all();
}

it('cria a frente pelo mesmo serviço da tela e devolve nome e branch', function () {
    $this->fronts->shouldReceive('create')->once()->withArgs(fn ($p, $name, $repos, $base) => $p->is($this->project) && $name === 'boleto' && $repos === [] && $base === null)
        ->andReturn(new Project(['name' => 'Loja — boleto', 'branch' => 'feature/boleto']));

    frontApi($this, 'POST', $this->project, '/front', ['name' => 'boleto'])->assertOk()
        ->assertJsonPath('name', 'Loja — boleto')->assertJsonPath('branch', 'feature/boleto');
});

it('frente no monorepo: repasse os repositórios e a base', function () {
    $this->mock(MonorepoService::class)->shouldReceive('isMonorepo')->andReturn(true);
    $this->fronts->shouldReceive('create')->once()->withArgs(fn ($p, $name, $repos, $base) => $repos === ['api', 'front'] && $base === 'develop')
        ->andReturn(new Project(['name' => 'Loja — x', 'branch' => 'feature/x']));

    frontApi($this, 'POST', $this->project, '/front', ['name' => 'x', 'repos' => ['api', 'front'], 'base' => 'develop'])->assertOk();
});

it('monorepo sem repositórios: 422 dizendo quais existem, sem criar nada', function () {
    $this->mock(MonorepoService::class)->shouldReceive('isMonorepo')->andReturn(true)->shouldReceive('sourceRepos')->andReturn(['api', 'front']);
    $this->fronts->shouldNotReceive('create');

    frontApi($this, 'POST', $this->project, '/front', ['name' => 'x'])->assertStatus(422)
        ->assertJsonPath('message', 'Diga os repositórios da frente: api, front.');
});

it('o serviço recusou (frente de frente, pasta existente...): 422 com a mensagem dele', function () {
    $this->fronts->shouldReceive('create')->andThrow(new RuntimeException('Instâncias não podem ter sub-instâncias — crie a partir do projeto principal.'));

    frontApi($this, 'POST', $this->front, '/front', ['name' => 'y'])->assertStatus(422)
        ->assertJsonPath('message', 'Instâncias não podem ter sub-instâncias — crie a partir do projeto principal.');
});

it('nome inválido: 422 sem chamar o serviço', function (mixed $name) {
    $this->fronts->shouldNotReceive('create');

    frontApi($this, 'POST', $this->project, '/front', ['name' => $name])->assertStatus(422);
})->with(['vazio' => '', 'barra' => '../x', 'longo' => str_repeat('a', 41), 'ausente' => null]);

it('base que começa com traço vira opção do git: 422', function () {
    $this->fronts->shouldNotReceive('create');

    frontApi($this, 'POST', $this->project, '/front', ['name' => 'ok', 'base' => '--force'])->assertStatus(422);
});

it('encerra a frente pelo serviço da tela', function () {
    $this->fronts->shouldReceive('destroy')->once()->withArgs(fn ($p, $confirmed) => $p->is($this->front) && $confirmed === false);

    frontApi($this, 'DELETE', $this->front, '/front')->assertOk()->assertJsonPath('message', 'Frente Loja — pix encerrada.');
});

it('encerrar com confirmar: repassa ao serviço', function () {
    $this->fronts->shouldReceive('destroy')->once()->withArgs(fn ($p, $confirmed) => $confirmed === true);

    frontApi($this, 'DELETE', $this->front, '/front', ['confirmed' => true])->assertOk();
});

it('branch não mergeada: 409 com a mensagem do serviço pra perguntar ao usuário', function () {
    $this->fronts->shouldReceive('destroy')->andThrow(new RuntimeException('A branch "feature/pix" ainda não foi mergeada. Encerrar mesmo assim vai deixar esse trabalho pra trás — confirme se é isso mesmo.'));

    frontApi($this, 'DELETE', $this->front, '/front')->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'ainda não foi mergeada'));
});

it('não encerra o projeto principal', function () {
    $this->fronts->shouldNotReceive('destroy');

    frontApi($this, 'DELETE', $this->project, '/front', ['confirmed' => true])->assertStatus(422)
        ->assertJsonPath('message', 'O Loja não é uma frente: só frente se encerra.');
});

it('não encerra a frente com pedido esperando o usuário', function () {
    app(Approvals::class)->create($this->front, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
    $this->fronts->shouldNotReceive('destroy');

    frontApi($this, 'DELETE', $this->front, '/front', ['confirmed' => true, 'force' => true])->assertStatus(409);
});

it('frente trabalhando: só com forcar', function () {
    $this->frontSession->update(['status' => AgentSession::STATUS_RUNNING]);
    $this->fronts->shouldReceive('destroy')->once();

    frontApi($this, 'DELETE', $this->front, '/front', ['confirmed' => true])->assertStatus(409)->assertJsonPath('busy', true);
    frontApi($this, 'DELETE', $this->front, '/front', ['confirmed' => true, 'force' => true])->assertOk();
});

it('fecha o chat: o runner encerra o processo da linha atual', function () {
    frontApi($this, 'POST', $this->front, '/stop')->assertOk()->assertJsonPath('message', 'Chat do Loja — pix fechado.');

    expect(runnerStops())->toBe(["http://runner/sessions/{$this->frontSession->id}/stop"]);
});

it('fechar o que já estava fechado diz isso', function () {
    $this->stopResponse = fn () => Http::response(['was_live' => false]);

    frontApi($this, 'POST', $this->front, '/stop')->assertOk()->assertJsonPath('message', 'O chat do Loja — pix já estava fechado.');
});

it('fechar: guardas do reiniciar', function () {
    $this->frontSession->update(['status' => AgentSession::STATUS_NEEDS_INPUT]);
    frontApi($this, 'POST', $this->front, '/stop')->assertStatus(409)->assertJsonPath('busy', true);

    app(Approvals::class)->create($this->front, 'permission', 'Bash', ['tool_input' => ['command' => 'ls']]);
    frontApi($this, 'POST', $this->front, '/stop', ['force' => true])->assertStatus(409);

    expect(runnerStops())->toBe([]);
});

it('fechar com o runner fora: 502', function () {
    $this->stopResponse = fn () => throw new ConnectionException('fora');

    frontApi($this, 'POST', $this->front, '/stop')->assertStatus(502);
});
