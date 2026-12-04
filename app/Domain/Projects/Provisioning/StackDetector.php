<?php

namespace App\Domain\Projects\Provisioning;

/**
 * O que uma pasta é — num lugar só (provisionamento, inspeção do repo no
 * formulário e o `status` do MCP cockpit usam isto). Ordem importa e é
 * esta: Laravel → Android nativo → Node/HTML. Compose do repo não é
 * detecção: é escolha do formulário (ComposeStack). Stack novo entra
 * aqui + uma classe *Stack com detect().
 */
final class StackDetector
{
    /**
     * @return array{laravel: bool, android: ?array<string, mixed>, node: ?array<string, mixed>}
     */
    public static function detect(string $dir): array
    {
        $laravel = LaravelStack::detect($dir);
        $android = $laravel ? null : AndroidStack::detect($dir);

        return [
            'laravel' => $laravel,
            'android' => $android,
            'node' => $laravel || $android ? null : NodeStack::detect($dir),
        ];
    }
}
