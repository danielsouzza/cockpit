<?php

namespace App\Domain\Integrations\Services;

use App\Models\Integration;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Token de Integrações → GitHub + chamadas de API usadas por "Novo
 * projeto" (listar repos, criar repo) e o env que autentica git por
 * HTTPS sem pôr o token na URL nem no argv — mesmo esquema do
 * PullRequestService (header via GIT_CONFIG_*), já que o container
 * `app` não tem a chave SSH do host.
 */
class GitHubClient
{
    public const API = 'https://api.github.com';

    public function connected(): bool
    {
        return Integration::where('driver', 'github')->exists();
    }

    public function token(): string
    {
        $integration = Integration::where('driver', 'github')->first();

        if (! $integration) {
            throw new RuntimeException('GitHub não conectado — conecte em Integrações.');
        }

        return $integration->credentials;
    }

    public function api(?string $token = null): PendingRequest
    {
        return Http::withToken($token ?? $this->token())
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(20);
    }

    /**
     * Env que faz qualquer `git` falar com github.com por HTTPS
     * autenticado. Vai como `KEY=VALUE` depois do `env -i` (ver
     * SafeSubprocessEnv) — nunca na linha de comando do git em si.
     *
     * @return array<string, string>
     */
    public function gitAuthEnv(?string $token = null): array
    {
        return [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
            'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic '.base64_encode('x-access-token:'.($token ?? $this->token())),
        ];
    }

    /**
     * Repos que o token enxerga (seus, de colaboração e das orgs),
     * mais recentes primeiro. Busca filtra por nome no lado de cá —
     * /search/repositories não cobre repo privado de org sem escopo extra.
     *
     * @return array<int, array{full_name: string, private: bool, default_branch: string, description: ?string, ssh_url: string, pushed_at: ?string}>
     */
    public function repositories(?string $query = null): array
    {
        $repos = [];

        for ($page = 1; $page <= 5; $page++) {
            $response = $this->api()->get(self::API.'/user/repos', [
                'per_page' => 100,
                'page' => $page,
                'sort' => 'pushed',
                'affiliation' => 'owner,collaborator,organization_member',
            ])->throw()->json();

            $repos = array_merge($repos, $response);

            if (count($response) < 100) {
                break;
            }
        }

        return collect($repos)
            ->when($query, fn ($c) => $c->filter(fn ($r) => str_contains(strtolower($r['full_name']), strtolower($query))))
            ->map(fn ($r) => [
                'full_name' => $r['full_name'],
                'private' => (bool) $r['private'],
                'default_branch' => $r['default_branch'] ?? 'main',
                'description' => $r['description'] ?? null,
                'ssh_url' => $r['ssh_url'],
                'pushed_at' => $r['pushed_at'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string> branches do repo (até 100)
     */
    public function branches(string $fullName): array
    {
        return collect($this->api()->get(self::API."/repos/{$fullName}/branches", ['per_page' => 100])->throw()->json())
            ->pluck('name')
            ->all();
    }

    /**
     * @return array<int, string> login do usuário + orgs onde ele pode criar repo
     */
    public function owners(): array
    {
        $me = $this->api()->get(self::API.'/user')->throw()->json('login');
        $orgs = $this->api()->get(self::API.'/user/orgs', ['per_page' => 100]);

        return array_values(array_unique([$me, ...collect($orgs->successful() ? $orgs->json() : [])->pluck('login')->all()]));
    }

    /**
     * @return array{full_name: string, ssh_url: string, clone_url: string}
     */
    public function createRepository(string $owner, string $name, bool $private, ?string $description = null): array
    {
        $me = $this->api()->get(self::API.'/user')->throw()->json('login');
        $endpoint = strcasecmp($owner, $me) === 0 ? '/user/repos' : "/orgs/{$owner}/repos";

        $response = $this->api()->post(self::API.$endpoint, [
            'name' => $name,
            'private' => $private,
            'description' => $description ?? '',
            'auto_init' => false,
        ]);

        if ($response->failed()) {
            $details = collect($response->json('errors', []))->pluck('message')->filter()->implode('; ');
            throw new RuntimeException('GitHub recusou criar o repo: '.($details ?: $response->json('message', "HTTP {$response->status()}")));
        }

        return [
            'full_name' => $response->json('full_name'),
            'ssh_url' => $response->json('ssh_url'),
            'clone_url' => $response->json('clone_url'),
        ];
    }

    /**
     * URL https + env de autenticação pra clonar $repository (owner/repo,
     * URL do GitHub ou qualquer outra URL git, que vai sem token).
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function cloneSpec(string $repository): array
    {
        $parsed = self::parse($repository);

        return [
            $parsed ? "https://github.com/{$parsed[0]}/{$parsed[1]}.git" : $repository,
            $parsed && $this->connected() ? $this->gitAuthEnv() : ['GIT_TERMINAL_PROMPT' => '0'],
        ];
    }

    /**
     * "owner/repo", URL https ou SSH → [owner, repo]; null se não for GitHub.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $repository): ?array
    {
        $repository = trim($repository);

        if (preg_match('~^([\w.-]+)/([\w.-]+?)(?:\.git)?$~', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        if (preg_match('~github\.com[:/]([^/]+)/([^/]+?)(?:\.git)?/?$~', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        return null;
    }
}
