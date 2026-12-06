<?php

use App\Domain\Projects\Services\MonorepoInstanceService;
use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;

// Frente de trabalho no espaço monorepo: uma pasta nova com um git worktree
// de cada repositório marcado, todos na mesma branch nova saindo do padrão
// do remoto (origin/main). Leva os .env fora do git, o vendor/ e as configs
// do Claude da raiz; o node_modules/ não. A frente também é monorepo.
beforeEach(function () {
    $this->tmp = sys_get_temp_dir().'/mono-front-'.uniqid();
    $this->root = "{$this->tmp}/mentor";
    config(['cockpit.projects_dir' => $this->tmp, 'cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    Http::fake(['*' => Http::response(['live' => []])]);
    $this->withoutVite();
    $this->mock(ProjectDockerService::class, fn ($m) => $m->shouldReceive('runningPaths')->andReturn([])->byDefault()->shouldReceive('isRunning')->andReturn(false)->byDefault());

    $this->git = $git = fn (string $dir, array $args) => trim(Process::path($dir)->run(['git', '-c', 'user.email=t@t', '-c', 'user.name=t', ...$args])->throw()->output());
    $repo = function (string $name, string $branch, bool $remote = true) use ($git) {
        $dir = "{$this->root}/{$name}";
        File::makeDirectory($dir, 0755, true);
        $git($dir, ['init', '-q', '-b', 'main']);
        File::put("{$dir}/.env.example", 'versionado');
        $git($dir, ['add', '.']);
        $git($dir, ['commit', '-q', '-m', 'init']);
        if ($remote) {
            $bare = "{$this->tmp}/remotes/{$name}.git";
            File::makeDirectory($bare, 0755, true);
            $git($bare, ['init', '-q', '--bare', '-b', 'main']);
            $git($dir, ['remote', 'add', 'origin', $bare]);
            $git($dir, ['push', '-q', 'origin', 'main']);
            $git($dir, ['remote', 'set-head', 'origin', 'main']);
        }
        // Commit só local: a frente sai do remoto, não do HEAD da raiz.
        $git($dir, ['checkout', '-q', '-b', $branch]);
        $git($dir, ['commit', '-q', '--allow-empty', '-m', 'local']);

        return $dir;
    };

    $this->api = $repo('api', 'feat/api');
    $this->front = $repo('front', 'feat/login');
    $this->legado = $repo('legado', 'main-local', remote: false);

    File::put("{$this->api}/.env", 'APP=api');
    File::put("{$this->api}/.env.example", 'mexido na raiz');
    File::makeDirectory("{$this->api}/vendor/pkg", 0755, true);
    File::put("{$this->api}/vendor/autoload.php", '<?php');
    File::put("{$this->front}/.env.local", 'NEXT=1');
    File::makeDirectory("{$this->front}/node_modules/react", 0755, true);
    $git($this->api, ['worktree', 'add', '-q', '-b', 'hotfix', "{$this->root}/api-hotfix", 'main']);

    File::put("{$this->root}/CLAUDE.md", '# Workspace');
    File::makeDirectory("{$this->root}/.claude/skills/preparar", 0755, true);
    File::put("{$this->root}/.claude/skills/preparar/SKILL.md", 'skill');
    File::put("{$this->root}/.claude/settings.json", '{}');
    File::makeDirectory("{$this->root}/planilha");
    File::put("{$this->root}/planilha/estado.json", '{}');

    $this->mono = Project::create(['name' => 'Mentor', 'slug' => 'mentor', 'path' => $this->root]);
    $this->frontPath = "{$this->tmp}/mentor-checkout";
});

afterEach(fn () => File::deleteDirectory($this->tmp));

function createFront($test, array $data = []): TestResponse
{
    return $test->post(route('instances.store', $test->mono), [...['name' => 'checkout', 'repos' => ['api', 'front']], ...$data]);
}

function branches($test, string $repo): array
{
    return explode("\n", ($test->git)($repo, ['branch', '--format=%(refname:short)']));
}

function nothingLeft($test): void
{
    expect(is_dir($test->frontPath))->toBeFalse()
        ->and(Project::count())->toBe(1)
        ->and(branches($test, $test->api))->not->toContain('feature/checkout')
        ->and(branches($test, $test->front))->not->toContain('feature/checkout');
}

describe('criar', function () {
    it('pasta nova só com os repos marcados, cada um na branch nova saindo do origin/main', function () {
        createFront($this)->assertRedirect();

        $front = Project::where('parent_project_id', $this->mono->id)->sole();
        expect($front->path)->toBe($this->frontPath)
            ->and($front->is_worktree)->toBeTrue()
            ->and($front->branch)->toBe('feature/checkout')
            ->and($front->vite_port)->toBeNull()
            ->and(is_dir("{$this->frontPath}/legado"))->toBeFalse();

        foreach (['api' => $this->api, 'front' => $this->front] as $name => $repo) {
            $dir = "{$this->frontPath}/{$name}";
            expect(($this->git)($dir, ['branch', '--show-current']))->toBe('feature/checkout')
                ->and(($this->git)($dir, ['rev-parse', 'HEAD']))->toBe(($this->git)($repo, ['rev-parse', 'origin/main']))
                ->and(($this->git)($repo, ['rev-parse', 'HEAD']))->not->toBe(($this->git)($repo, ['rev-parse', 'origin/main']));
        }

        $service = app(MonorepoService::class);
        expect($service->isMonorepo($front))->toBeTrue()
            ->and($service->repoNames($front))->toBe(['api', 'front']);
    });

    it('leva os .env fora do git e o vendor, não o node_modules nem o .env versionado', function () {
        createFront($this)->assertRedirect();

        expect(File::get("{$this->frontPath}/api/.env"))->toBe('APP=api')
            ->and(File::get("{$this->frontPath}/api/.env.example"))->toBe('versionado')
            ->and(File::get("{$this->frontPath}/api/vendor/autoload.php"))->toBe('<?php')
            ->and(is_dir("{$this->frontPath}/api/vendor/pkg"))->toBeTrue()
            ->and(File::get("{$this->frontPath}/front/.env.local"))->toBe('NEXT=1')
            ->and(file_exists("{$this->frontPath}/front/node_modules"))->toBeFalse();
    });

    it('raiz: arquivos soltos e o .claude inteiro, com os hooks do Cockpit; pasta comum não', function () {
        createFront($this)->assertRedirect();

        $settings = json_decode(File::get("{$this->frontPath}/.claude/settings.json"), true);
        expect(File::get("{$this->frontPath}/CLAUDE.md"))->toBe('# Workspace')
            ->and(File::get("{$this->frontPath}/.claude/skills/preparar/SKILL.md"))->toBe('skill')
            ->and($settings['hooks'])->toHaveKey('Stop')
            ->and(file_exists("{$this->frontPath}/planilha"))->toBeFalse();
    });

    it('busca o remoto antes: sai do origin/main de agora, não do que a raiz viu por último', function () {
        // Alguém mergeou no GitHub: o remoto andou e a raiz ainda não buscou.
        $bare = "{$this->tmp}/remotes/api.git";
        ($this->git)($this->api, ['push', '-q', 'origin', 'feat/api:refs/heads/merge-alheio']);
        $novo = ($this->git)($bare, ['rev-parse', 'merge-alheio']);
        ($this->git)($bare, ['update-ref', 'refs/heads/main', $novo]);
        expect(($this->git)($this->api, ['rev-parse', 'origin/main']))->not->toBe($novo);

        createFront($this)->assertRedirect();

        expect(($this->git)("{$this->frontPath}/api", ['rev-parse', 'HEAD']))->toBe($novo);
    });

    it('repo sem remoto sai do próprio HEAD', function () {
        createFront($this, ['repos' => ['legado']])->assertRedirect();

        expect(($this->git)("{$this->frontPath}/legado", ['rev-parse', 'HEAD']))->toBe(($this->git)($this->legado, ['rev-parse', 'HEAD']));
    });
});

describe('recusas sem deixar nada', function () {
    it('nenhum repo marcado', function () {
        createFront($this, ['repos' => []])->assertSessionHasErrors('repos');
        nothingLeft($this);
    });

    it('repo fora da lista ou worktree solto', function (string $repo) {
        createFront($this, ['repos' => ['api', $repo]])->assertSessionHasErrors('repos');
        nothingLeft($this);
    })->with(['api-hotfix', 'planilha', '../api']);

    it('pasta já existe', function () {
        File::makeDirectory($this->frontPath);
        createFront($this)->assertSessionHasErrors('name');
        expect(Project::count())->toBe(1)->and(branches($this, $this->api))->not->toContain('feature/checkout');
    });

    it('sem nome', function () {
        createFront($this, ['name' => ''])->assertSessionHasErrors('name');
        nothingLeft($this);
    });

    it('branch existente não vale no monorepo', function () {
        createFront($this, ['existing' => true, 'base' => 'main'])->assertSessionHasErrors('existing');
        nothingLeft($this);
    });

    it('frente de frente', function () {
        createFront($this)->assertRedirect();
        $front = Project::where('parent_project_id', $this->mono->id)->sole();

        $this->post(route('instances.store', $front), ['name' => 'outra', 'repos' => ['api']])
            ->assertSessionHasErrors(['name' => 'Instâncias não podem ter sub-instâncias — crie a partir do projeto principal.']);
        expect(Project::count())->toBe(2);
    });

    it('o serviço também recusa sem a validação do formulário (nenhum repo, ou fora da lista)', function (array $repos, string $message) {
        expect(fn () => app(MonorepoInstanceService::class)->create($this->mono, 'checkout', $repos))->toThrow(RuntimeException::class, $message);
        nothingLeft($this);
    })->with([
        'nenhum' => [[], 'Marque pelo menos um repositório.'],
        'worktree solto' => [['api', 'api-hotfix'], 'Repositório fora do espaço: api-hotfix.'],
        'fora da raiz' => [['../api'], 'Repositório fora do espaço: ../api.'],
    ]);

    it('branch já existe no 2º repo: desfaz o 1º', function () {
        ($this->git)($this->front, ['branch', 'feature/checkout']);

        createFront($this)->assertSessionHasErrors('name');

        expect(is_dir($this->frontPath))->toBeFalse()
            ->and(Project::count())->toBe(1)
            ->and(branches($this, $this->api))->not->toContain('feature/checkout')
            ->and(branches($this, $this->front))->toContain('feature/checkout')
            ->and(($this->git)($this->api, ['worktree', 'list']))->not->toContain('mentor-checkout');
    });
});

describe('encerrar', function () {
    beforeEach(function () {
        createFront($this)->assertRedirect();
        $this->instance = Project::where('parent_project_id', $this->mono->id)->sole();
    });

    it('sem commit novo: encerra direto, tira os worktrees e a pasta, a branch fica', function () {
        $this->delete(route('instances.destroy', $this->instance))->assertRedirect(route('projects.show', $this->mono->id));

        expect(is_dir($this->frontPath))->toBeFalse()
            ->and(Project::count())->toBe(1)
            ->and(($this->git)($this->api, ['worktree', 'list']))->not->toContain('mentor-checkout')
            ->and(branches($this, $this->api))->toContain('feature/checkout');
    });

    it('mergeado no remoto (PR no GitHub) e a raiz não buscou: encerra direto', function () {
        $dir = "{$this->frontPath}/front";
        ($this->git)($dir, ['commit', '-q', '--allow-empty', '-m', 'trabalho']);
        ($this->git)($dir, ['push', '-q', 'origin', 'feature/checkout']);
        $bare = "{$this->tmp}/remotes/front.git";
        ($this->git)($bare, ['update-ref', 'refs/heads/main', ($this->git)($bare, ['rev-parse', 'feature/checkout'])]);

        $this->delete(route('instances.destroy', $this->instance))->assertRedirect(route('projects.show', $this->mono->id));

        expect(is_dir($this->frontPath))->toBeFalse()->and(Project::count())->toBe(1);
    });

    it('commit não mergeado: pede confirmação citando o repo e não mexe em nada', function () {
        ($this->git)("{$this->frontPath}/front", ['commit', '-q', '--allow-empty', '-m', 'trabalho']);

        $this->delete(route('instances.destroy', $this->instance))->assertSessionHasErrors(['instance' => 'A branch "feature/checkout" ainda não foi mergeada em: front. Encerrar mesmo assim vai deixar esse trabalho pra trás — confirme se é isso mesmo.']);
        expect(is_dir("{$this->frontPath}/front"))->toBeTrue()->and(Project::count())->toBe(2);

        $this->delete(route('instances.destroy', $this->instance), ['confirmed' => true])->assertRedirect();
        expect(is_dir($this->frontPath))->toBeFalse()
            ->and(Project::count())->toBe(1)
            ->and(branches($this, $this->front))->toContain('feature/checkout');
    });
});

describe('tela', function () {
    it('monorepo oferece os repos de verdade pra frente (sem worktree solto)', function () {
        $this->get(route('projects.show', $this->mono))->assertOk()
            ->assertInertia(fn ($page) => $page->where('frontRepos', ['api', 'front', 'legado']));
    });

    it('a frente é monorepo, mostra os repos dela e oferece os da raiz', function () {
        createFront($this)->assertRedirect();
        $front = Project::where('parent_project_id', $this->mono->id)->sole();

        $this->get(route('projects.show', $front))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('project.monorepo', true)
                ->where('repos.0.name', 'api')
                ->where('repos.1.name', 'front')
                ->where('frontRepos', ['api', 'front', 'legado']));
    });

    it('espaço comum não oferece repos', function () {
        $api = Project::create(['name' => 'API', 'slug' => 'api', 'path' => $this->api]);

        $this->get(route('projects.show', $api))->assertOk()
            ->assertInertia(fn ($page) => $page->where('frontRepos', null));
    });
});
