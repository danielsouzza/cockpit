<?php

use App\Domain\Projects\Presenters\SpaceTree;
use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Domain\Projects\Services\PullRequestService;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

// Espaço monorepo: pasta sem .git na raiz com vários repositórios dentro
// (ex.: novo_mentor/ com mento_app_2/ e mentor-frontend/). O Claude dele
// trabalha na raiz; o Cockpit mostra os repositórios, faz PR do escolhido
// e agrupa os projetos cadastrados de dentro da pasta.
beforeEach(function () {
    $this->root = sys_get_temp_dir().'/mono-'.uniqid();
    config(['cockpit.projects_dir' => dirname($this->root), 'cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Http::fake(['*' => Http::response(['live' => []])]);
    $this->mock(ProjectDockerService::class, fn ($m) => $m->shouldReceive('runningPaths')->andReturn([])->byDefault()->shouldReceive('isRunning')->andReturn(false)->byDefault());

    $git = fn (string $dir, array $args) => Process::path($dir)->run(['git', ...$args])->throw();
    $repo = function (string $name, string $branch) use ($git) {
        $dir = "{$this->root}/{$name}";
        File::makeDirectory($dir, 0755, true);
        $git($dir, ['init', '-q', '-b', $branch]);
        $git($dir, ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '--allow-empty', '-m', 'init']);

        return $dir;
    };
    $this->api = $repo('api', 'main');
    $this->front = $repo('front', 'feat/login');
    File::put("{$this->front}/novo.txt", 'x');
    File::put("{$this->front}/outro.txt", 'y');
    File::makeDirectory("{$this->root}/docs");
    File::makeDirectory("{$this->root}/node_modules/pacote/.git", 0755, true);
    File::makeDirectory("{$this->root}/.oculto/.git", 0755, true);
    File::makeDirectory("{$this->root}/grupo/fundo/.git", 0755, true); // 2º nível não entra
    $git($this->api, ['worktree', 'add', '-q', '-b', 'hotfix', "{$this->root}/api-hotfix"]);

    $this->mono = Project::create(['name' => 'Mentor', 'slug' => 'mentor', 'path' => $this->root]);
    $this->service = app(MonorepoService::class);
});

afterEach(fn () => File::deleteDirectory($this->root));

describe('repositórios do espaço', function () {
    it('raiz sem .git é monorepo e lista os repositórios de 1º nível, com branch e alterações', function () {
        $repos = collect($this->service->repos($this->mono))->keyBy('name');

        expect($this->service->isMonorepo($this->mono))->toBeTrue()
            ->and($repos->keys()->all())->toBe(['api', 'api-hotfix', 'front'])
            ->and($repos['front'])->toMatchArray(['branch' => 'feat/login', 'changes' => 2, 'path' => $this->front, 'project_id' => null])
            ->and($repos['api'])->toMatchArray(['branch' => 'main', 'changes' => 0])
            ->and($repos['api-hotfix']['branch'])->toBe('hotfix');
    });

    it('HEAD destacado mostra o commit no lugar da branch', function () {
        Process::path($this->api)->run(['git', 'checkout', '-q', '--detach'])->throw();
        $sha = trim(Process::path($this->api)->run(['git', 'rev-parse', '--short', 'HEAD'])->output());

        expect(collect($this->service->repos($this->mono))->firstWhere('name', 'api')['branch'])->toBe($sha);
    });

    it('aponta o projeto cadastrado daquela pasta', function () {
        $api = Project::create(['name' => 'Mentor API', 'slug' => 'mentor-api', 'path' => $this->api]);

        expect(collect($this->service->repos($this->mono))->firstWhere('name', 'api')['project_id'])->toBe($api->id);
    });

    it('pasta que é repositório, instância ou o assistente não é monorepo', function () {
        $api = Project::create(['name' => 'API', 'slug' => 'api', 'path' => $this->api]);
        $instance = Project::create(['name' => 'docs', 'slug' => 'docs', 'path' => "{$this->root}/docs", 'is_worktree' => true, 'parent_project_id' => $api->id]);
        $assistant = Project::create(['name' => 'J', 'slug' => '_assistant', 'path' => "{$this->root}/docs", 'kind' => Project::KIND_ASSISTANT]);

        expect($this->service->isMonorepo($api))->toBeFalse()
            ->and($this->service->isMonorepo($instance))->toBeFalse()
            ->and($this->service->isMonorepo($assistant))->toBeFalse()
            ->and($this->service->repos($api))->toBe([]);
    });

    it('só aceita repositório da lista', function () {
        expect($this->service->repoPath($this->mono, 'front'))->toBe($this->front)
            ->and(fn () => $this->service->repoPath($this->mono, 'docs'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->service->repoPath($this->mono, '../api'))->toThrow(InvalidArgumentException::class);
    });
});

describe('tela do espaço', function () {
    it('monorepo traz a marca e os repositórios; não tem frente', function () {
        $this->get(route('projects.show', $this->mono))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('project.monorepo', true)
                ->where('repos.2.name', 'front')
                ->where('repos.2.branch', 'feat/login'));

        $this->post(route('instances.store', $this->mono), ['name' => 'nova', 'base' => 'main'])
            ->assertSessionHasErrors(['name' => 'Espaço monorepo não tem frente: crie a frente no projeto do repositório.']);
        expect(Project::count())->toBe(1);
    });

    it('projeto comum não muda', function () {
        $api = Project::create(['name' => 'API', 'slug' => 'api', 'path' => $this->api]);

        $this->get(route('projects.show', $api))->assertOk()
            ->assertInertia(fn ($page) => $page->where('project.monorepo', false)->where('repos', []));
    });
});

describe('PR do repositório escolhido', function () {
    it('no monorepo exige o repositório, e só um da lista', function () {
        $this->getJson(route('projects.pull-request.show', $this->mono))->assertStatus(422)->assertJsonPath('message', 'Escolha o repositório do PR.');
        $this->getJson(route('projects.pull-request.show', ['project' => $this->mono, 'repo' => 'docs']))->assertStatus(422);
    });

    it('usa a pasta do repositório e a conta do GitHub do projeto cadastrado nela', function () {
        $mine = Integration::create(['driver' => 'github', 'name' => 'Pessoal', 'credentials' => 'tok', 'external_user_id' => 'eu']);
        $work = Integration::create(['driver' => 'github', 'name' => 'Work', 'credentials' => 'tok', 'external_user_id' => 'work']);
        $this->mono->update(['github_integration_id' => $mine->id]);
        Project::create(['name' => 'Front', 'slug' => 'front', 'path' => $this->front, 'github_integration_id' => $work->id]);
        $pr = $this->mock(PullRequestService::class);
        $pr->shouldReceive('context')->once()->withArgs(fn (Project $p) => $p->path === $this->front && $p->githubAccount()?->is($work))->andReturn(['branch' => 'feat/login']);
        $pr->shouldReceive('create')->once()->withArgs(fn (Project $p, $title) => $p->path === $this->front && $title === 'Login')->andReturn(['url' => 'u']);

        $this->getJson(route('projects.pull-request.show', ['project' => $this->mono, 'repo' => 'front']))->assertOk()->assertJsonPath('branch', 'feat/login');
        $this->postJson(route('projects.pull-request.store', $this->mono), ['repo' => 'front', 'title' => 'Login', 'base' => 'main'])->assertOk();

        expect($this->mono->fresh()->path)->toBe($this->root);
    });

    it('repositório sem projeto cadastrado usa a conta do monorepo', function () {
        $mine = Integration::create(['driver' => 'github', 'name' => 'Pessoal', 'credentials' => 'tok', 'external_user_id' => 'eu']);
        $this->mono->update(['github_integration_id' => $mine->id]);
        $this->mock(PullRequestService::class)->shouldReceive('context')->once()->withArgs(fn (Project $p) => $p->githubAccount()?->is($mine))->andReturn([]);

        $this->getJson(route('projects.pull-request.show', ['project' => $this->mono, 'repo' => 'api']))->assertOk();
    });
});

describe('agrupamento na lista de espaços', function () {
    it('projetos de dentro da pasta ficam dentro do monorepo, não soltos', function () {
        $api = Project::create(['name' => 'Mentor API', 'slug' => 'mentor-api', 'path' => $this->api]);
        // pasta irmã com o mesmo prefixo, e repositório (não é monorepo): fica fora
        File::makeDirectory("{$this->root}2/.git", 0755, true);
        Project::create(['name' => 'Outro', 'slug' => 'outro', 'path' => "{$this->root}2"]);

        $tree = app(SpaceTree::class)->all()->keyBy('name');

        expect($tree->keys()->all())->toBe(['Mentor', 'Outro'])
            ->and($tree['Mentor']['monorepo'])->toBeTrue()
            ->and(collect($tree['Mentor']['members'])->pluck('id')->all())->toBe([$api->id])
            ->and($tree['Outro']['members'])->toBe([]);
        File::deleteDirectory("{$this->root}2");
    });

    it('monorepo dentro de monorepo: o projeto fica com o mais próximo', function () {
        File::makeDirectory("{$this->root}/docs/sub/.git", 0755, true);
        $inner = Project::create(['name' => 'Docs', 'slug' => 'docs', 'path' => "{$this->root}/docs"]);
        $deep = Project::create(['name' => 'Sub', 'slug' => 'sub', 'path' => "{$this->root}/docs/sub"]);

        $tree = app(SpaceTree::class)->all()->keyBy('name');

        expect(collect($tree['Docs']['members'])->pluck('id')->all())->toBe([$deep->id])
            ->and(collect($tree['Mentor']['members'])->pluck('id')->all())->toBe([])
            ->and($tree->has('Docs'))->toBeTrue();
    });
});

it('o assistente sabe o que tem dentro do monorepo', function () {
    Project::create(['name' => 'Mentor API', 'slug' => 'mentor-api', 'path' => $this->api]);

    $projects = collect($this->withToken('secret')->getJson('/api/assistant/projects')->assertOk()->json('projects'))->keyBy('name');

    expect($projects['Mentor']['repos'])->toBe(['api', 'api-hotfix', 'front'])
        ->and($projects['Mentor API']['inside'])->toBe('Mentor')
        ->and($projects['Mentor']['inside'])->toBeNull();
});
