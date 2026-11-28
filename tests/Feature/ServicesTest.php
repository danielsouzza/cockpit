<?php

use App\Domain\Services\ServiceAdoption;
use App\Domain\Services\ServiceDatabases;
use App\Domain\Services\ServiceManager;
use App\Models\Project;
use App\Models\Service;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->ran = [];
    $this->ps = '';
    Process::fake(function ($process) {
        $command = implode(' ', (array) $process->command);
        $this->ran[] = ['command' => $command, 'input' => $process->input];

        return match (true) {
            str_contains($command, 'docker ps -a') => Process::result($this->ps),
            str_contains($command, 'docker inspect') => Process::result('mysql:8.0|{"3306/tcp":[{"HostIp":"","HostPort":"3306"}]}'),
            default => Process::result(''),
        };
    });
});

it('instala um serviço com docker run, sem senha no argv', function () {
    $service = app(ServiceManager::class)->create('mysql', 'mysql', null, 3307);

    $run = collect($this->ran)->first(fn ($r) => str_contains($r['command'], 'docker run'));
    $password = $service->credential('root_password');

    expect($service->container)->toBe('cockpit-mysql')
        ->and($service->version)->toBe('8.4')
        ->and(strlen($password))->toBe(24)
        ->and($run['command'])->toContain('--network proxy')
        ->toContain('-v cockpit-svc-mysql:/var/lib/mysql')
        ->toContain('-p 127.0.0.1:3307:3306')
        ->toContain('--env-file /dev/stdin')
        ->toContain('mysql:8.4')
        ->not->toContain($password)
        ->and($run['input'])->toContain("MYSQL_ROOT_PASSWORD={$password}");
});

it('expõe ferramentas pelo Traefik em {nome}.localhost', function () {
    app(ServiceManager::class)->create('mailpit', 'mail');

    $run = collect($this->ran)->first(fn ($r) => str_contains($r['command'], 'docker run'))['command'];

    expect($run)->toContain('Host(`mail.localhost`)')->toContain('loadbalancer.server.port=8025');
});

it('recusa nome usado por projeto', function () {
    Project::create(['name' => 'crm', 'slug' => 'crm', 'path' => '/tmp/crm']);

    expect(fn () => app(ServiceManager::class)->create('redis', 'crm'))->toThrow(RuntimeException::class);
    expect(Service::count())->toBe(0);
});

it('desfaz o registro se o docker run falhar', function () {
    Process::fake(['*' => Process::result('', 'boom', 1)]);

    expect(fn () => app(ServiceManager::class)->create('redis', 'redis'))->toThrow(RuntimeException::class, 'boom');
    expect(Service::count())->toBe(0);
});

it('cria banco + usuário no serviço e guarda a senha', function () {
    $service = Service::create(['type' => 'mysql', 'name' => 'mysql', 'version' => '8.4', 'container' => 'cockpit-mysql', 'credentials' => ['root_password' => 'root']]);

    [$database, $created] = app(ServiceDatabases::class)->create($service, 'Loja App', password: 's3nha');

    $sql = collect($this->ran)->pluck('input')->implode("\n");
    expect($database->name)->toBe('loja_app')
        ->and($database->username)->toBe('loja_app_user')
        ->and($database->fresh()->password)->toBe('s3nha')
        ->and($created)->toBeTrue()
        ->and($sql)->toContain('CREATE DATABASE IF NOT EXISTS `loja_app`')
        ->toContain("IDENTIFIED BY 's3nha'");
});

it('dá as variáveis de conexão no padrão Laravel', function () {
    $service = Service::create(['type' => 'postgres', 'name' => 'pg', 'version' => '17-alpine', 'container' => 'cockpit-pg', 'credentials' => ['root_password' => 'x']]);
    $database = $service->databases()->create(['name' => 'app', 'username' => 'app_user', 'password' => 'p']);

    expect(app(ServiceManager::class)->connectionEnv($service, $database))->toMatchArray([
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => 'cockpit-pg',
        'DB_PORT' => '5432',
        'DB_DATABASE' => 'app',
        'DB_PASSWORD' => 'p',
    ]);
});

it('adota a infra antiga sem recriar e liga projetos pelo .env', function () {
    $this->ps = "infra-mysql\trunning\tUp 2 days\ninfra-redis\trunning\tUp 2 days\nother\trunning\tUp";
    $dir = sys_get_temp_dir().'/cockpit-adopt-'.uniqid();
    File::ensureDirectoryExists($dir);
    file_put_contents("{$dir}/.env", "DB_HOST=infra-mysql\nDB_DATABASE=loja\nDB_USERNAME=loja_user\nDB_PASSWORD=\"segredo\"\nREDIS_HOST=infra-redis\n");
    $project = Project::create(['name' => 'Loja', 'slug' => 'loja', 'path' => $dir]);

    $result = app(ServiceAdoption::class)->run();

    $mysql = Service::where('container', 'infra-mysql')->first();
    expect($result['adopted'])->toBe(['infra-mysql', 'infra-redis'])
        ->and($mysql->managed)->toBeFalse()
        ->and($mysql->version)->toBe('8.0')
        ->and($mysql->host_port)->toBe(3306)
        ->and($project->services()->count())->toBe(2)
        ->and($mysql->databases()->first()->password)->toBe('segredo')
        ->and(collect($this->ran)->pluck('command')->filter(fn ($c) => str_contains($c, 'docker run') || str_contains($c, 'docker rm')))->toBeEmpty();

    File::deleteDirectory($dir);
});

it('lista serviços na tela', function () {
    $this->ps = "cockpit-redis\trunning\tUp 1 hour";
    Service::create(['type' => 'redis', 'name' => 'redis', 'version' => '7-alpine', 'container' => 'cockpit-redis']);

    $this->get(route('services.index'))->assertOk()->assertInertia(fn ($page) => $page
        ->component('Services/Index')
        ->where('services.0.state', 'running')
        ->where('services.0.host', 'cockpit-redis')
        ->has('catalog'));
});

it('services:install pula categoria que já tem serviço', function () {
    Service::create(['type' => 'mailhog', 'name' => 'mailhog', 'version' => 'latest', 'container' => 'infra-mailhog', 'managed' => false]);

    $this->artisan('services:install', ['types' => ['mailpit', 'redis']])->assertSuccessful();

    expect(Service::pluck('type')->sort()->values()->all())->toBe(['mailhog', 'redis']);
});
