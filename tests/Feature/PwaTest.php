<?php

// Cockpit instalável (PWA): manifesto, ícones, service worker e a página
// de fora do ar. O navegador só oferece "Instalar" com tudo isso no lugar.

it('o manifesto abre o app na raiz, em janela própria, com os ícones que existem', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest)->toMatchArray([
        'name' => 'Cockpit',
        'start_url' => '/',
        'scope' => '/',
        'display' => 'standalone',
    ])->and($manifest['theme_color'])->toMatch('/^#[0-9a-f]{6}$/i');

    $sizes = collect($manifest['icons'])->map(fn ($icon) => $icon['sizes'].' '.($icon['purpose'] ?? 'any'))->all();
    expect($sizes)->toContain('192x192 any', '512x512 any', '512x512 maskable');

    // Nunca em /icons/: o Apache do Debian tem `Alias /icons/` pros ícones dele (404 pra nós).
    expect(collect($manifest['icons'])->pluck('src')->filter(fn ($src) => str_starts_with($src, '/icons/')))->toBeEmpty();

    foreach ($manifest['icons'] as $icon) {
        $file = public_path(ltrim($icon['src'], '/'));
        expect(is_file($file))->toBeTrue("falta {$icon['src']}");
        [$width, $height] = getimagesize($file);
        expect("{$width}x{$height}")->toBe($icon['sizes']);
    }
});

it('toda página liga o manifesto, a cor do tema e o ícone da Apple', function () {
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('<link rel="manifest" href="/manifest.webmanifest">')
        ->toContain('<meta name="theme-color"')
        ->toContain('<link rel="apple-touch-icon" href="/app-icons/apple-touch-icon.png">');
});

it('o service worker só guarda a página de fora do ar e nunca a API nem as telas', function () {
    $sw = file_get_contents(public_path('sw.js'));

    expect($sw)->toContain("'/offline.html'")
        ->toContain("request.mode !== 'navigate'")
        ->toContain('notificationclick')
        ->and(is_file(public_path('offline.html')))->toBeTrue()
        ->and(file_get_contents(public_path('offline.html')))->toContain('docker compose up -d');
});
