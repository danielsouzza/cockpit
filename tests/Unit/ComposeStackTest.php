<?php

use App\Domain\Projects\Provisioning\ComposeStack;

// Formato do `docker compose config --format json` (stack estilo Ticketz).
function ticketzServices(): array
{
    return [
        'backend' => [
            'build' => ['context' => './backend'],
            'ports' => [['target' => 3000, 'published' => '8080']],
            'networks' => ['ticketz' => null],
            'environment' => [
                'BACKEND_URL' => 'http://localhost:3000/backend',
                'FRONTEND_URL' => 'http://localhost:3000',
                'FRONTEND_HOST' => 'localhost',
                'FRONTEND_PORT' => '3000',
                'REDIS_OPT_LIMITER_DURATION' => '3000',
                'REDIS_URI' => 'redis://redis:6379',
            ],
        ],
        'frontend' => [
            'build' => ['context' => './frontend'],
            'ports' => [['target' => 80, 'published' => '3000']],
            'networks' => ['ticketz' => null],
            'environment' => ['BACKEND_HOST' => 'localhost', 'BACKEND_PORT' => '3000', 'BACKEND_PATH' => '/backend'],
        ],
        'postgres' => ['image' => 'postgres:16-alpine', 'expose' => ['5432'], 'networks' => ['ticketz' => null]],
        'sidekick' => [
            'image' => 'ghcr.io/ticketz-oss/ticketz-sidekick:latest',
            'profiles' => ['do-not-start'],
            'environment' => ['FRONTEND_HOST' => 'localhost'],
        ],
    ];
}

it('ordena os compose: padrão, local, dev… e prod por último', function () {
    $dir = sys_get_temp_dir().'/compose-candidates-'.uniqid();
    mkdir($dir);
    foreach (['docker-compose-acme.yaml', 'docker-compose-local.yaml', 'docker-compose-dev.yaml', 'docker-compose.override.yml', 'mkdocs.yml'] as $f) {
        touch("{$dir}/{$f}");
    }

    expect(ComposeStack::candidates($dir))->toBe(['docker-compose-local.yaml', 'docker-compose-dev.yaml', 'docker-compose-acme.yaml']);

    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});

it('escolhe como entrada quem publica a 80, com a porta interna', function () {
    $services = ticketzServices();

    expect(ComposeStack::guessWeb($services))->toBe('frontend')
        ->and(ComposeStack::internalPort($services['frontend']))->toBe(80)
        ->and(ComposeStack::internalPort($services['backend']))->toBe(3000);
});

it('sugere variáveis de localhost → {host} e *PORT* da entrada → 80', function () {
    expect(ComposeStack::suggestEnv(ticketzServices(), 3000))->toBe([
        'backend' => [
            'BACKEND_URL' => 'http://{host}/backend',
            'FRONTEND_URL' => 'http://{host}',
            'FRONTEND_HOST' => '{host}',
            'FRONTEND_PORT' => '80',
        ],
        'frontend' => [
            'BACKEND_HOST' => '{host}',
            'BACKEND_PORT' => '80',
        ],
    ]);
});

it('troca também o domínio real que o repo usa com a porta da entrada', function () {
    $services = ticketzServices();
    $services['backend']['environment'] = [
        'BACKEND_URL' => 'http://obiflow.obisoft.dev:3000/backend',
        'FRONTEND_HOST' => 'obiflow.obisoft.dev',
        'MAIL_FROM' => 'no-reply@obiflow.obisoft.dev.br',
        'OTHER_HOST' => 'api.obiflow.obisoft.dev',
    ];
    $services['frontend']['environment'] = ['BACKEND_HOST' => 'obiflow.obisoft.dev'];

    expect(ComposeStack::suggestEnv($services, 3000))->toBe([
        'backend' => ['BACKEND_URL' => 'http://{host}/backend', 'FRONTEND_HOST' => '{host}'],
        'frontend' => ['BACKEND_HOST' => '{host}'],
    ]);
});

it('mantém a porta de outro serviço em localhost:porta', function () {
    $services = ['web' => ['ports' => [['target' => 80, 'published' => '3000']], 'environment' => ['API' => 'http://localhost:8080/api']]];

    expect(ComposeStack::suggestEnv($services, 3000))->toBe(['web' => ['API' => 'http://{host}:8080/api']]);
});

it('gera override: tira portas do host, Traefik na entrada, variáveis escapadas', function () {
    $yaml = ComposeStack::override(ticketzServices(), 'frontend', 80, 'acme-shop', [
        'backend' => ['FRONTEND_URL' => 'http://acme-shop.localhost', 'SECRET' => 'a$b"c'],
    ], 'proxy');

    expect($yaml)
        ->toContain("  frontend:\n    ports: !reset []\n    networks:\n      - ticketz\n      - proxy\n")
        ->toContain('traefik.http.routers.acme-shop.rule=Host(`acme-shop.localhost`)')
        ->toContain('traefik.http.services.acme-shop.loadbalancer.server.port=80')
        ->toContain("  backend:\n    ports: !reset []\n    environment:\n")
        ->toContain('      FRONTEND_URL: "http://acme-shop.localhost"')
        ->toContain('      SECRET: "a$$b\"c"')
        ->not->toContain('postgres:')
        ->toEndWith("networks:\n  proxy:\n    external: true\n");
});

it('liga serviços extras na rede da infra sem Traefik', function () {
    $yaml = ComposeStack::override(ticketzServices(), 'frontend', 80, 'loja', [], 'proxy', ['backend']);

    expect($yaml)->toContain("  backend:\n    ports: !reset []\n    networks:\n      - ticketz\n      - proxy\n")
        ->and(substr_count($yaml, 'traefik.enable=true'))->toBe(1);
});
