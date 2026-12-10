<?php

use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Jobs\ProvisionProject;
use App\Models\Project;
use App\Models\ProjectProvision;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/worktree-provision-'.uniqid();
    $path = $this->root.'/repo';
    File::makeDirectory($path, 0755, true);
    $this->git = fn (string $directory, array $args) => Process::path($directory)->run([
        'git', '-c', 'user.name=Test', '-c', 'user.email=test@example.test', ...$args,
    ])->throw()->output();
    ($this->git)($path, ['init', '-q', '-b', 'main']);
    ($this->git)($path, ['commit', '-q', '--allow-empty', '-m', 'Initial']);
    File::put($path.'/.env', '');
    File::put($path.'/docker-compose.override.yml', "services: {}\n");
    $this->parent = Project::create(['name' => 'Repo', 'slug' => 'repo', 'path' => $path]);
    Process::fake(["*'docker'*" => Process::result()]);
});

afterEach(fn () => File::deleteDirectory($this->root));

it('queues a front once, then releases its generated branch when the front closes', function () {
    Bus::fake([ProvisionProject::class]);

    $submit = fn () => $this->post(route('instances.store', $this->parent), ['name' => 'Pix', 'base' => 'main']);
    $submit()->assertRedirect();
    $provision = ProjectProvision::sole();
    $submit()->assertRedirect(route('provisions.show', $provision));
    Bus::assertDispatchedTimes(ProvisionProject::class, 1);
    expect(is_dir($provision->path))->toBeFalse();

    app()->call([new ProvisionProject($provision), 'handle']);
    $provision->refresh();
    expect($provision->status)->toBe('succeeded')
        ->and($provision->project->branch)->toBe('feature/pix')
        ->and($provision->log)->toContain('Criando worktree', 'Subindo containers');

    app(WorktreeInstanceService::class)->destroy($provision->project, true);
    expect(is_dir($provision->path))->toBeFalse()
        ->and(trim(($this->git)($this->parent->path, ['branch', '--list', 'feature/pix'])))->toBe('');

    $submit()->assertRedirect();
    Bus::assertDispatchedTimes(ProvisionProject::class, 2);
});

it('archives unmerged commits from a generated branch when closing a front', function () {
    $worktrees = app(WorktreeInstanceService::class);
    $front = $worktrees->create($this->parent, 'Pix', 'main');
    ($this->git)($front->path, ['commit', '-q', '--allow-empty', '-m', 'Unmerged']);
    $tip = ($this->git)($front->path, ['rev-parse', 'HEAD']);

    $worktrees->destroy($front, true);

    expect(trim(($this->git)($this->parent->path, ['branch', '--list', 'feature/pix'])))->toBe('')
        ->and(($this->git)($this->parent->path, ['rev-parse', "archive/cockpit/{$front->id}-pix"]))->toBe($tip);
});

it('keeps the branch explicitly selected for an existing-branch front', function () {
    Bus::fake([ProvisionProject::class]);
    ($this->git)($this->parent->path, ['branch', 'feature/pix']);
    $this->post(route('instances.store', $this->parent), [
        'name' => 'Pix', 'base' => 'feature/pix', 'existing' => true,
    ])->assertRedirect();

    $provision = ProjectProvision::sole();
    app()->call([new ProvisionProject($provision), 'handle']);
    app(WorktreeInstanceService::class)->destroy($provision->refresh()->project, true);

    expect(($this->git)($this->parent->path, ['rev-parse', 'feature/pix']))
        ->toBe(($this->git)($this->parent->path, ['rev-parse', 'main']));
});
