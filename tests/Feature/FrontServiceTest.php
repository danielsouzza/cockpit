<?php

use App\Domain\Projects\Services\FrontService;
use App\Domain\Projects\Services\MonorepoInstanceService;
use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Models\AgentSession;
use App\Models\Project;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Criar e encerrar frente, igual pela tela e pelo assistente: monorepo vai
// pro MonorepoInstanceService, repositório comum pro WorktreeInstanceService.
// Encerrar também fecha o `claude` da frente no runner (a pasta sumiu).
beforeEach(function () {
    config(['cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Http::fake(['*' => Http::response(['was_live' => true])]);

    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => '/tmp/loja-'.uniqid()]);
    $this->front = Project::create(['name' => 'Loja — pix', 'slug' => 'loja-pix', 'path' => '/tmp/loja-pix-'.uniqid(), 'parent_project_id' => $this->project->id, 'branch' => 'feature/pix', 'is_worktree' => true]);
    $this->session = $this->front->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    $this->monorepo = $this->mock(MonorepoService::class);
    $this->worktrees = $this->mock(WorktreeInstanceService::class);
    $this->monoFronts = $this->mock(MonorepoInstanceService::class);
});

function frontStops(): array
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (Request $r) => str_ends_with($r->url(), '/stop'))->map(fn (Request $r) => $r->url())->values()->all();
}

it('repositório comum: worktree com nome e base', function () {
    $this->monorepo->shouldReceive('isMonorepo')->andReturn(false);
    $this->worktrees->shouldReceive('create')->once()->with($this->project, 'boleto', 'develop', false)->andReturn($this->front);
    $this->monoFronts->shouldNotReceive('create');

    expect(app(FrontService::class)->create($this->project, 'boleto', [], 'develop'))->toBe($this->front);
});

it('monorepo: frente com os repositórios', function () {
    $this->monorepo->shouldReceive('isMonorepo')->andReturn(true);
    $this->monoFronts->shouldReceive('create')->once()->with($this->project, 'boleto', ['api'])->andReturn($this->front);
    $this->worktrees->shouldNotReceive('create');

    app(FrontService::class)->create($this->project, 'boleto', ['api']);
});

it('encerra a frente comum e fecha o claude dela no runner', function () {
    $this->monorepo->shouldReceive('isMonorepo')->with(Mockery::on(fn ($p) => $p->is($this->project)))->andReturn(false);
    $this->worktrees->shouldReceive('destroy')->once()->with($this->front, true);

    app(FrontService::class)->destroy($this->front, true);

    expect(frontStops())->toBe(["http://runner/sessions/{$this->session->id}/stop"]);
});

it('encerra a frente do monorepo pelo serviço do monorepo', function () {
    $this->monorepo->shouldReceive('isMonorepo')->andReturn(true);
    $this->monoFronts->shouldReceive('destroy')->once()->with($this->front, false);
    $this->worktrees->shouldNotReceive('destroy');

    app(FrontService::class)->destroy($this->front);

    expect(frontStops())->toHaveCount(1);
});

it('recusado (branch não mergeada): o claude da frente continua aberto', function () {
    $this->monorepo->shouldReceive('isMonorepo')->andReturn(false);
    $this->worktrees->shouldReceive('destroy')->andThrow(new RuntimeException('confirme'));

    expect(fn () => app(FrontService::class)->destroy($this->front))->toThrow(RuntimeException::class, 'confirme');
    expect(frontStops())->toBe([]);
});

it('frente que nunca abriu o claude: encerra sem chamar o runner', function () {
    $this->session->delete();
    $this->monorepo->shouldReceive('isMonorepo')->andReturn(false);
    $this->worktrees->shouldReceive('destroy')->once();

    app(FrontService::class)->destroy($this->front);

    expect(frontStops())->toBe([]);
});
