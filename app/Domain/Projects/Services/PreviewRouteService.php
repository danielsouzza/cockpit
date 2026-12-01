<?php

namespace App\Domain\Projects\Services;

use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Várias sessões de preview ao mesmo tempo (admin + cliente lado a lado,
 * sem aba anônima): cada sessão abre num subdomínio próprio —
 * `s1.shop.localhost`, `s2.shop.localhost` — e o navegador separa
 * cookies por hostname. Funciona porque os projetos usam
 * `SESSION_DOMAIN=null` (cookie host-only); com `.shop.localhost` ali,
 * os subdomínios voltariam a compartilhar a sessão.
 *
 * O router Traefik de cada projeto só casa `Host(slug.localhost)` (ou o
 * host trocado à mão no override — Project::previewHost()). Em vez
 * de mexer no compose do projeto (exigiria recriar o container), escreve
 * um router extra no file provider do Traefik (`~/infra/traefik`, dir
 * montado em `cockpit.traefik_dynamic_dir`) apontando `*.slug.localhost`
 * pro MESMO service que o docker provider já registrou — descoberto pela
 * API do Traefik, não assumido igual ao slug.
 * Traefik recarrega o arquivo sozinho (`--providers.file.watch`).
 */
class PreviewRouteService
{
    public function ensure(Project $project): void
    {
        $host = $project->previewHost();
        $service = $this->findService($host);

        $regex = '^[a-z0-9-]+\.'.preg_quote($host).'$';

        // JSON é YAML válido — evita depender de symfony/yaml pra um
        // arquivo de seis linhas.
        $config = json_encode([
            'http' => [
                'routers' => [
                    "cockpit-preview-{$project->slug}" => [
                        'rule' => "HostRegexp(`{$regex}`)",
                        'service' => $service,
                        'entryPoints' => ['web'],
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $dir = config('cockpit.traefik_dynamic_dir');
        File::ensureDirectoryExists($dir);
        File::put("{$dir}/preview-{$project->slug}.yml", $config."\n");
    }

    private function findService(string $host): string
    {
        try {
            $routers = Http::timeout(5)->get(config('cockpit.traefik_api_url').'/api/http/routers')->throw()->json();
        } catch (\Throwable $e) {
            throw new RuntimeException('Não consegui falar com a API do Traefik: '.$e->getMessage());
        }

        foreach ($routers as $router) {
            if (($router['provider'] ?? null) === 'docker' && str_contains($router['rule'] ?? '', "Host(`{$host}`)")) {
                $service = $router['service'];

                return str_contains($service, '@') ? $service : "{$service}@docker";
            }
        }

        throw new RuntimeException("Nenhum router Traefik pra {$host} — os containers do projeto estão rodando?");
    }
}
