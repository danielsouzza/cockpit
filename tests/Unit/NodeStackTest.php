<?php

use App\Domain\Projects\Provisioning\NodeStack;

function nodeProject(array $files): string
{
    $dir = sys_get_temp_dir().'/node-stack-'.uniqid();
    mkdir($dir);
    foreach ($files as $name => $content) {
        file_put_contents("{$dir}/{$name}", is_array($content) ? json_encode($content) : $content);
    }

    return $dir;
}

it('detecta Vite com npm e versão do Node pelo Dockerfile', function () {
    $dir = nodeProject([
        'package.json' => ['scripts' => ['dev' => 'vite', 'build' => 'vue-tsc -b && vite build', 'preview' => 'vite preview'], 'dependencies' => ['vue' => '^3'], 'devDependencies' => ['vite' => '^5']],
        'package-lock.json' => '{}',
        'Dockerfile' => "# syntax=docker/dockerfile:1\nFROM node:20-alpine AS build\n",
    ]);

    expect(NodeStack::detect($dir))->toMatchArray([
        'kind' => 'node',
        'label' => 'Vite',
        'node' => 20,
        'install' => 'npm ci',
        'command' => 'npm run dev -- --host 0.0.0.0 --port 5173 --strictPort',
        'port' => 5173,
    ]);
});

it('usa pnpm via corepack e .nvmrc', function () {
    $dir = nodeProject([
        'package.json' => ['scripts' => ['dev' => 'next dev', 'start' => 'next start'], 'dependencies' => ['next' => '15']],
        'pnpm-lock.yaml' => '',
        '.nvmrc' => "v24.1.0\n",
    ]);

    expect(NodeStack::detect($dir))->toMatchArray([
        'label' => 'Next.js',
        'node' => 24,
        'install' => 'corepack pnpm install --frozen-lockfile',
        'command' => 'corepack pnpm run dev -H 0.0.0.0 -p 3000',
        'port' => 3000,
    ]);
});

it('CRA roda start com HOST/PORT por variável', function () {
    $dir = nodeProject(['package.json' => ['scripts' => ['start' => 'react-scripts start', 'build' => 'react-scripts build'], 'dependencies' => ['react-scripts' => '5']]]);

    $preset = NodeStack::detect($dir);

    expect($preset['command'])->toBe('npm run start')
        ->and($preset['install'])->toBe('npm install')
        ->and($preset['env'])->toMatchArray(['HOST' => '0.0.0.0', 'PORT' => '3000', 'WDS_SOCKET_PORT' => '0']);
});

it('Node genérico cai no start com PORT', function () {
    $dir = nodeProject(['package.json' => ['scripts' => ['start' => 'node server.js'], 'engines' => ['node' => '>=18']]]);

    expect(NodeStack::detect($dir))->toMatchArray(['label' => 'Node', 'node' => 22, 'command' => 'npm run start', 'port' => 3000]);
});

it('HTML sem scripts vira nginx; pasta vazia não é Node', function () {
    expect(NodeStack::detect(nodeProject(['index.html' => '<h1>oi</h1>'])))->toMatchArray(['kind' => 'static', 'port' => 80])
        ->and(NodeStack::detect(nodeProject(['README.md' => 'x'])))->toBeNull();
});

it('gera compose com dev server, instalação condicional e Traefik', function () {
    $yaml = NodeStack::compose(
        ['kind' => 'node', 'node' => 20, 'install' => 'npm ci', 'command' => 'npm run dev -- --host 0.0.0.0 --port 5173', 'port' => 5173],
        'rota-rios',
        ['VITE_API' => 'http://api.localhost/$x'],
        '1000:1000',
        'proxy',
        'package-lock.json',
    );

    expect($yaml)
        ->toContain('image: node:20-bookworm')
        ->toContain('user: "1000:1000"')
        ->toContain('- .:/app')
        ->toContain('[ ! -d node_modules ] || [ package-lock.json -nt node_modules ]; then npm ci; touch node_modules; fi; exec npm run dev')
        ->toContain('VITE_API: "http://api.localhost/$$x"')
        ->toContain('HOME: "/tmp"')
        ->toContain('traefik.http.routers.rota-rios.rule=Host(`rota-rios.localhost`)')
        ->toContain('loadbalancer.server.port=5173')
        ->toContain("networks:\n  proxy:\n    external: true");
});

it('estático monta a pasta no nginx na porta 80', function () {
    $yaml = NodeStack::compose(['kind' => 'static', 'port' => 80], 'site', [], '1000:1000', 'proxy', null);

    expect($yaml)->toContain('image: nginx:alpine')
        ->toContain('.:/usr/share/nginx/html:ro')
        ->toContain('loadbalancer.server.port=80')
        ->not->toContain('command:');
});
