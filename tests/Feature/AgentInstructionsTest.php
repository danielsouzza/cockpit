<?php

use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/projetos-'.uniqid();
    config(['cockpit.projects_dir' => $this->root, 'cockpit.hook_token' => 'secret', 'cockpit.agent_runner_url' => 'http://runner']);
    $this->runnerDown = false;
    $this->saved = null;
    Http::fake(function ($request) {
        if ($this->runnerDown) {
            throw new ConnectionException('Connection refused');
        }
        if ($request->method() === 'PUT') {
            $this->saved = $request['content'];
        }

        return Http::response(['path' => '/home/u/.claude/CLAUDE.md', 'content' => $this->saved ?? "# global\n", 'skills' => ['graphify', 'slides']]);
    });
});

afterEach(fn () => File::deleteDirectory($this->root));

it('mostra as instruções globais vindas do agent-runner', function () {
    $this->getJson(route('settings.instructions'))
        ->assertOk()
        ->assertJsonPath('content', "# global\n")
        ->assertJsonPath('skills', ['graphify', 'slides']);

    Http::assertSent(fn ($r) => $r->url() === 'http://runner/instructions' && $r->hasHeader('Authorization', 'Bearer secret'));
});

it('salva as instruções globais no agent-runner', function () {
    $this->putJson(route('settings.instructions.update'), ['content' => "# novo\n"])
        ->assertOk()
        ->assertJsonPath('content', "# novo\n");

    expect($this->saved)->toBe("# novo\n");
});

it('recusa instruções sem texto ou grandes demais, sem chamar o agent-runner', function () {
    $this->putJson(route('settings.instructions.update'), [])->assertStatus(422);
    $this->putJson(route('settings.instructions.update'), ['content' => ['x']])->assertStatus(422);
    $this->putJson(route('settings.instructions.update'), ['content' => str_repeat('x', 205 * 1024)])->assertStatus(422);

    Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
});

it('agent-runner fora do ar vira erro claro, não 500', function () {
    $this->runnerDown = true;

    $this->getJson(route('settings.instructions'))->assertStatus(502)->assertJsonPath('message', fn ($m) => str_contains($m, 'agent-runner'));
});

it('lista o que o agente do espaço lê: global, pastas acima até a do projeto, e as skills', function () {
    File::makeDirectory("{$this->root}/ws/app/.claude/skills/testes", 0755, true);
    File::makeDirectory("{$this->root}/ws/app/.claude/skills/deploy", 0755, true);
    File::put("{$this->root}/ws/CLAUDE.md", 'pai');
    File::put("{$this->root}/ws/app/CLAUDE.md", 'projeto');
    File::put("{$this->root}/ws/app/CLAUDE.local.md", 'local');
    File::put("{$this->root}/ws/app/.claude/CLAUDE.md", 'dot-claude');
    $project = Project::create(['name' => 'App', 'slug' => 'app', 'path' => "{$this->root}/ws/app"]);

    $data = $this->getJson(route('projects.instructions', $project))->assertOk()->json();

    expect(collect($data['files'])->pluck('content')->all())->toBe(["# global\n", 'pai', 'projeto', 'local', 'dot-claude'])
        ->and($data['files'][0]['scope'])->toBe('global')
        ->and($data['files'][1]['path'])->toBe("{$this->root}/ws/CLAUDE.md")
        ->and($data['skills']['project'])->toBe(['deploy', 'testes'])
        ->and($data['skills']['global'])->toBe(['graphify', 'slides']);
});

it('não lê arquivos de fora da pasta de projetos', function () {
    File::makeDirectory("{$this->root}", 0755, true);
    $outside = sys_get_temp_dir().'/fora-'.uniqid();
    File::makeDirectory("{$outside}/.claude/skills/segredo", 0755, true);
    File::put("{$outside}/CLAUDE.md", 'segredo');
    File::put("{$outside}/.claude/CLAUDE.md", 'segredo');
    $project = Project::create(['name' => 'Fora', 'slug' => 'fora', 'path' => $outside]);

    $data = $this->getJson(route('projects.instructions', $project))->assertOk()->json();

    expect(collect($data['files'])->pluck('content')->all())->toBe(["# global\n"])
        ->and($data['skills']['project'])->toBe([]);
    File::deleteDirectory($outside);
});

it('sem agent-runner a cadeia do espaço ainda mostra os arquivos locais', function () {
    File::makeDirectory("{$this->root}/app", 0755, true);
    File::put("{$this->root}/app/CLAUDE.md", 'projeto');
    $project = Project::create(['name' => 'App', 'slug' => 'app', 'path' => "{$this->root}/app"]);
    $this->runnerDown = true;

    $data = $this->getJson(route('projects.instructions', $project))->assertOk()->json();

    expect(collect($data['files'])->pluck('content')->all())->toBe(['projeto'])
        ->and($data['global_error'])->toContain('agent-runner');
});
