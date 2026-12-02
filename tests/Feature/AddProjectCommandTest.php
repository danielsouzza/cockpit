<?php

use App\Models\Project;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/projetos-'.uniqid();
    config(['cockpit.projects_dir' => $this->root, 'cockpit.host_path' => '/cockpit']);
    File::makeDirectory("{$this->root}/loja/.git/info", 0755, true);
    File::makeDirectory("{$this->root}/workspace", 0755, true);
});

afterEach(fn () => File::deleteDirectory($this->root));

it('cadastra uma pasta que já existe: hooks, exclude no git e slug pelo nome', function () {
    $this->artisan('projects:add', ['path' => "{$this->root}/loja", '--name' => 'Loja Virtual'])->assertSuccessful();

    $project = Project::where('path', "{$this->root}/loja")->first();
    expect($project)->name->toBe('Loja Virtual')->slug->toBe('loja-virtual')
        ->and(file_get_contents("{$this->root}/loja/.claude/settings.json"))->toContain('cockpit-hook.php')
        ->and(file_get_contents("{$this->root}/loja/.git/info/exclude"))->toContain('/.claude/settings.json');
});

it('sem --name usa o nome da pasta; pasta sem git não ganha .gitignore', function () {
    $this->artisan('projects:add', ['path' => "{$this->root}/workspace/"])->assertSuccessful();

    expect(Project::where('path', "{$this->root}/workspace")->value('name'))->toBe('workspace')
        ->and(file_exists("{$this->root}/workspace/.gitignore"))->toBeFalse();
});

it('recusa pasta já cadastrada, inexistente ou fora da pasta de projetos', function () {
    $this->artisan('projects:add', ['path' => "{$this->root}/loja"])->assertSuccessful();

    $this->artisan('projects:add', ['path' => "{$this->root}/loja"])->assertFailed();
    $this->artisan('projects:add', ['path' => "{$this->root}/nao-existe"])->assertFailed();
    $this->artisan('projects:add', ['path' => sys_get_temp_dir()])->assertFailed();
    $this->artisan('projects:add', ['path' => "{$this->root}/loja/../../etc"])->assertFailed();

    expect(Project::count())->toBe(1);
});
