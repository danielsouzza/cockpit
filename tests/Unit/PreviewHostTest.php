<?php

use App\Models\Project;

function projectWithOverride(string $slug, ?string $override): Project
{
    $dir = sys_get_temp_dir().'/preview-host-'.uniqid();
    mkdir($dir);
    if ($override !== null) {
        file_put_contents("{$dir}/docker-compose.override.yml", $override);
    }

    return new Project(['slug' => $slug, 'path' => $dir]);
}

it('sem override usa slug.localhost', function () {
    expect(projectWithOverride('shop', null)->previewHost())->toBe('shop.localhost');
});

it('host trocado à mão no router do projeto vale', function () {
    $override = '- "traefik.http.routers.site-yara.rule=Host(`yjaraviagens.localhost`)"';

    expect(projectWithOverride('site-yara', $override)->previewHost())->toBe('yjaraviagens.localhost');
});

it('com api, ws e s3, fica com o do router do projeto', function () {
    $override = implode("\n", [
        '- traefik.http.routers.onfluent-api.rule=Host(`api.onfluent.localhost`)',
        '- traefik.http.routers.onfluent-ws.rule=Host(`ws.onfluent.localhost`)',
        '- traefik.http.routers.onfluent.rule=Host(`onfluent.localhost`)',
    ]);

    expect(projectWithOverride('onfluent', $override)->previewHost())->toBe('onfluent.localhost');
});

it('sem router com o nome do projeto, o host mais curto', function () {
    $override = implode("\n", [
        '- traefik.http.routers.app-api.rule=Host(`api.loja.localhost`)',
        '- traefik.http.routers.app-web.rule=Host(`loja.localhost`)',
    ]);

    expect(projectWithOverride('outro', $override)->previewHost())->toBe('loja.localhost');
});
