<?php

use App\Models\Project;
use App\Models\Service;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Process::fake();
    $this->dir = sys_get_temp_dir().'/cockpit-env-'.uniqid();
    File::ensureDirectoryExists("{$this->dir}/backend");
    File::ensureDirectoryExists("{$this->dir}/node_modules/x");
    file_put_contents("{$this->dir}/.env", "# app\nAPP_NAME=\"Loja\"\n\nDB_HOST=old\n");
    file_put_contents("{$this->dir}/.env.example", "X=1\n");
    file_put_contents("{$this->dir}/backend/.env", "SECRET=a\n");
    file_put_contents("{$this->dir}/node_modules/x/.env", "NOPE=1\n");
    $this->project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => $this->dir]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('lista os .env e lê o arquivo como texto', function () {
    $this->getJson(route('projects.env.show', $this->project))
        ->assertOk()
        ->assertJsonPath('files', ['.env', 'backend/.env'])
        ->assertJsonPath('content', "# app\nAPP_NAME=\"Loja\"\n\nDB_HOST=old\n");
});

it('salva o texto no arquivo', function () {
    $this->putJson(route('projects.env.update', $this->project), [
        'file' => '.env',
        'content' => "# app\r\nAPP_NAME=\"Loja 2\"\n\nNEW=x",
    ])->assertOk();

    expect(file_get_contents("{$this->dir}/.env"))->toBe("# app\nAPP_NAME=\"Loja 2\"\n\nNEW=x\n");
});

it('recusa arquivo fora da lista', function () {
    $this->putJson(route('projects.env.update', $this->project), ['file' => '../../etc/passwd', 'content' => ''])->assertStatus(422);
    $this->getJson(route('projects.env.show', [$this->project, 'file' => 'node_modules/x/.env']))->assertStatus(422);
});

it('liga um serviço e grava as variáveis de conexão', function () {
    $redis = Service::create(['type' => 'redis', 'name' => 'redis', 'version' => '7-alpine', 'container' => 'cockpit-redis']);

    $this->postJson(route('projects.env.connect', $this->project), ['service_id' => $redis->id, 'file' => '.env'])->assertOk();

    expect(file_get_contents("{$this->dir}/.env"))->toContain("REDIS_HOST=cockpit-redis\nREDIS_PORT=6379")
        ->and($this->project->services()->pluck('name')->all())->toBe(['redis']);
});

it('liga um banco existente do serviço', function () {
    $mysql = Service::create(['type' => 'mysql', 'name' => 'mysql', 'version' => '8.4', 'container' => 'cockpit-mysql', 'credentials' => ['root_password' => 'r']]);
    $db = $mysql->databases()->create(['name' => 'loja', 'username' => 'loja_user', 'password' => 'pw']);

    $this->postJson(route('projects.env.connect', $this->project), ['service_id' => $mysql->id, 'file' => '.env', 'database' => (string) $db->id])->assertOk();

    expect(file_get_contents("{$this->dir}/.env"))->toContain('DB_HOST=cockpit-mysql')->toContain('DB_DATABASE=loja')->toContain('DB_PASSWORD=pw')
        ->not->toContain('DB_HOST=old');
});
