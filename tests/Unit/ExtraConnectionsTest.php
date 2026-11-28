<?php

use App\Domain\Projects\Provisioning\LaravelStack;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cockpit-extra-'.uniqid();
    mkdir($this->dir.'/config', 0755, true);
    file_put_contents($this->dir.'/config/database.php', <<<'PHP'
    <?php
    return [
        'connections' => [
            'sqlite' => ['driver' => 'sqlite', 'database' => env('DB_DATABASE', database_path('database.sqlite'))],
            'mysql' => [
                'driver' => 'mysql',
                'host' => env('DB_HOST', '127.0.0.1'),
                'database' => env('DB_DATABASE', 'forge'),
            ],
            'mysql_audit' => [
                'driver' => 'mysql',
                'url' => env('DATABASE_URL'),
                'host' => env('DB_HOST_AUDIT', '127.0.0.1'),
                'port' => env('DB_PORT_AUDIT', '3306'),
                'database' => env('DB_DATABASE_AUDIT', 'forge'),
                'username' => env('DB_USERNAME_AUDIT', 'forge'),
                'password' => env('DB_PASSWORD_AUDIT', ''),
            ],
            'pgsql_legacy' => [
                'driver' => 'pgsql',
                'host' => env('LEGACY_DB_HOST', '127.0.0.1'),
                'database' => env('LEGACY_DB_DATABASE', 'forge'),
            ],
        ],
    ];
    PHP);
});

afterEach(function () {
    unlink($this->dir.'/config/database.php');
    rmdir($this->dir.'/config');
    rmdir($this->dir);
});

it('acha conexões extras do mesmo motor com host próprio', function () {
    expect(LaravelStack::extraConnections($this->dir, 'mysql'))->toBe([
        'audit' => [
            'host' => 'DB_HOST_AUDIT',
            'port' => 'DB_PORT_AUDIT',
            'database' => 'DB_DATABASE_AUDIT',
            'username' => 'DB_USERNAME_AUDIT',
            'password' => 'DB_PASSWORD_AUDIT',
        ],
    ]);
});

it('separa por motor e ignora projeto sem config', function () {
    expect(LaravelStack::extraConnections($this->dir, 'pgsql'))->toHaveKey('legacy')
        ->and(LaravelStack::extraConnections('/nao/existe', 'mysql'))->toBe([]);
});
