<?php

namespace App\Domain\Projects\Provisioning;

use RuntimeException;

/**
 * Templates do "Novo projeto" = pastas em templates/ com um
 * template.json (ver templates/README.md). Pastas começando com `_`
 * são stubs compartilhados, não templates.
 */
class TemplateCatalog
{
    /**
     * @return array<int, array{slug: string, name: string, description: string, tags: array<int, string>, stack: string, package: string, frontend: bool, create: array<int, string>}>
     */
    public function all(): array
    {
        $templates = [];

        foreach (glob(base_path('templates/*/template.json')) ?: [] as $file) {
            $slug = basename(dirname($file));

            if (str_starts_with($slug, '_')) {
                continue;
            }

            $data = json_decode((string) file_get_contents($file), true);

            if (! is_array($data) || empty($data['name']) || empty($data['stack'])) {
                continue;
            }

            $templates[] = [
                'slug' => $slug,
                'name' => $data['name'],
                'description' => $data['description'] ?? '',
                'tags' => $data['tags'] ?? [],
                'stack' => $data['stack'],
                'package' => $data['package'] ?? '',
                'frontend' => (bool) ($data['frontend'] ?? true),
                // stack node: pacote create-* + flags (sem prompts).
                'create' => array_values(array_map('strval', (array) ($data['create'] ?? []))),
            ];
        }

        usort($templates, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $templates;
    }

    public function find(string $slug): array
    {
        foreach ($this->all() as $template) {
            if ($template['slug'] === $slug) {
                return $template;
            }
        }

        throw new RuntimeException("Template \"{$slug}\" não existe.");
    }

    public static function stackPath(string $stack): string
    {
        return base_path("templates/_stacks/{$stack}");
    }
}
