<?php

use App\Domain\Integrations\Services\GitHubClient;
use App\Domain\Projects\Provisioning\LocalFiles;
use App\Domain\Services\ServiceDatabases;

it('substitui, descomenta ou acrescenta chaves no .env', function () {
    $env = "APP_NAME=Laravel\n# DB_HOST=127.0.0.1\nDB_CONNECTION=sqlite\n";

    $env = LocalFiles::setEnv($env, 'APP_NAME', '"Meu App"');
    $env = LocalFiles::setEnv($env, 'DB_HOST', 'infra-mysql');
    $env = LocalFiles::setEnv($env, 'DB_CONNECTION', 'mysql');
    $env = LocalFiles::setEnv($env, 'VITE_PORT', '5200');

    expect($env)->toBe("APP_NAME=\"Meu App\"\nDB_HOST=infra-mysql\nDB_CONNECTION=mysql\nVITE_PORT=5200\n");
});

it('não interpreta $ e \\ do valor como referência de regex', function () {
    expect(LocalFiles::setEnv("DB_PASSWORD=x\n", 'DB_PASSWORD', 'a$1b\\2'))->toBe("DB_PASSWORD=a\$1b\\2\n");
});

it('prefere a linha ativa à comentada', function () {
    $env = "# DB_HOST=old\nDB_HOST=current\n";

    expect(LocalFiles::setEnv($env, 'DB_HOST', 'new'))->toBe("# DB_HOST=old\nDB_HOST=new\n");
});

it('entende owner/repo, https e ssh do GitHub', function (string $input, ?array $expected) {
    expect(GitHubClient::parse($input))->toBe($expected);
})->with([
    ['owner/repo', ['owner', 'repo']],
    ['https://github.com/owner/my.repo.git', ['owner', 'my.repo']],
    ['git@github.com:owner/repo.git', ['owner', 'repo']],
    ['https://gitlab.com/owner/repo.git', null],
]);

it('gera identificador SQL seguro', function () {
    expect(ServiceDatabases::identifier('zz-smoke-react'))->toBe('zz_smoke_react')
        ->and(ServiceDatabases::identifier("x'; DROP--"))->toBe('x_drop')
        ->and(ServiceDatabases::identifier('---'))->toBe('app');
});
