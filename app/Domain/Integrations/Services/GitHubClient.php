<?php

namespace App\Domain\Integrations\Services;

use App\Models\Integration;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Contas de Integrações → GitHub + chamadas de API usadas por "Novo
 * projeto" (listar repos, criar repo) e o env que autentica git por
 * HTTPS sem pôr o token na URL nem no argv — mesmo esquema do
 * PullRequestService (header via GIT_CONFIG_*), já que o container
 * `app` não tem a chave SSH do host.
 *
 * Várias contas: listar repos e owners junta todas; clonar, ver branches
 * e criar repo usam a conta que enxerga o repo / é dona do owner. Com
 * using($conta), tudo vai por aquela conta.
 */
class GitHubClient
{
    public const API = 'https://api.github.com';

    private ?Integration $account = null;

    /** Cópia que fala com o GitHub só por $account (null = padrão). */
    public function using(?Integration $account): static
    {
        $client = clone $this;
        $client->account = $account;

        return $client;
    }

    public function connected(): bool
    {
        return Integration::query()->github()->exists();
    }

    public function token(): string
    {
        $integration = $this->account ?? Integration::defaultGitHub();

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
     * Conta que enxerga owner/repo. Com uma conta só, ela (sem chamar a
     * API); com várias, a primeira que acessa o repo; null se nenhuma.
     */
    public function accountForRepository(string $fullName): ?Integration
    {
        $accounts = $this->accounts();

        if ($accounts->count() <= 1) {
            return $accounts->first();
        }

        return $accounts->first(fn (Integration $a) => $this->api($a->credentials)->get(self::API."/repos/{$fullName}")->successful());
    }

    /** Conta que pode criar repo em $owner (o próprio login ou uma org dela); senão a padrão. */
    public function accountForOwner(string $owner): ?Integration
    {
        $accounts = $this->accounts();

        if ($accounts->count() <= 1) {
            return $accounts->first();
        }

        return $accounts->first(fn (Integration $a) => in_array(strtolower($owner), array_map('strtolower', rescue(fn () => $this->ownersOf($a->credentials), [], false)), true))
            ?? $accounts->first();
    }

    /**
     * Repos que as contas enxergam (seus, de colaboração e das orgs),
     * mais recentes primeiro. Busca filtra por nome no lado de cá —
     * /search/repositories não cobre repo privado de org sem escopo extra.
     *
     * Cada repo vem com a conta que o enxerga (account_id/account); repo
     * que várias enxergam fica com a primeira (a padrão vem antes).
     *
     * @return array<int, array{full_name: string, private: bool, default_branch: string, description: ?string, ssh_url: string, pushed_at: ?string, account_id: ?int, account: ?string}>
     */
    public function repositories(?string $query = null): array
    {
        return $this->eachToken(fn (string $token, ?Integration $account) => array_map(
            fn (array $r) => [...$r, 'account_id' => $account?->id, 'account' => $account?->external_user_id],
            $this->repositoriesOf($token),
        ))
            ->unique('full_name')
            ->sortByDesc('pushed_at')
            ->when($query, fn ($c) => $c->filter(fn ($r) => str_contains(strtolower($r['full_name']), strtolower($query))))
            ->map(fn ($r) => [
                'full_name' => $r['full_name'],
                'private' => (bool) $r['private'],
                'default_branch' => $r['default_branch'] ?? 'main',
                'description' => $r['description'] ?? null,
                'ssh_url' => $r['ssh_url'],
                'pushed_at' => $r['pushed_at'] ?? null,
                'account_id' => $r['account_id'],
                'account' => $r['account'],
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string> branches do repo (até 100)
     */
    public function branches(string $fullName): array
    {
        $token = ($this->account ?? $this->accountForRepository($fullName))?->credentials;

        return collect($this->api($token)->get(self::API."/repos/{$fullName}/branches", ['per_page' => 100])->throw()->json())
            ->pluck('name')
            ->all();
    }

    /**
     * @return array<int, string> logins das contas + orgs onde elas podem criar repo
     */
    public function owners(): array
    {
        return array_values(array_unique($this->eachToken(fn (string $token) => $this->ownersOf($token))->all()));
    }

    /**
     * @return array{full_name: string, ssh_url: string, clone_url: string}
     */
    public function createRepository(string $owner, string $name, bool $private, ?string $description = null): array
    {
        $token = ($this->account ?? $this->accountForOwner($owner))?->credentials ?? $this->token();
        $me = $this->api($token)->get(self::API.'/user')->throw()->json('login');
        $endpoint = strcasecmp($owner, $me) === 0 ? '/user/repos' : "/orgs/{$owner}/repos";

        $response = $this->api($token)->post(self::API.$endpoint, [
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
        $account = $parsed ? ($this->account ?? $this->accountForRepository("{$parsed[0]}/{$parsed[1]}")) : null;

        return [
            $parsed ? "https://github.com/{$parsed[0]}/{$parsed[1]}.git" : $repository,
            $account ? $this->gitAuthEnv($account->credentials) : ['GIT_TERMINAL_PROMPT' => '0'],
        ];
    }

    /**
     * "owner/repo", URL https ou SSH → [owner, repo]; null se não for GitHub.
     * Aceita alias de host do ~/.ssh/config (git@github.com-trabalho:… ou
     * git@github-trabalho:…), o jeito comum de usar duas contas pelo SSH.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $repository): ?array
    {
        $repository = trim($repository);

        if (preg_match('~^([\w.-]+)/([\w.-]+?)(?:\.git)?$~', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        if (preg_match('~github\.com(?:-[\w.-]+)?[:/]([^/]+)/([^/]+?)(?:\.git)?/?$~', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        // SCP com alias que não leva ".com": git@github-trabalho:owner/repo
        if (preg_match('~^[\w.-]+@github[\w.-]*:([^/]+)/([^/]+?)(?:\.git)?/?$~', $repository, $m)) {
            return [$m[1], $m[2]];
        }

        return null;
    }

    /** @return Collection<int, Integration> a padrão primeiro, depois por ordem de conexão */
    private function accounts(): Collection
    {
        if ($this->account) {
            return collect([$this->account]);
        }

        $defaultId = Integration::defaultGitHub()?->id;

        return Integration::query()->github()->get()->sortBy(fn (Integration $a) => $a->id === $defaultId ? 0 : 1)->values();
    }

    /**
     * Junta $fetch($token, $conta) de cada conta. Com várias, conta que
     * falha (token revogado, sem rede pra ela) é pulada — só erra se
     * todas falharem. Sem conta nenhuma, token() dá o erro de "não conectado".
     */
    private function eachToken(callable $fetch): Collection
    {
        $accounts = $this->accounts();

        if ($accounts->isEmpty()) {
            return collect($fetch($this->token(), null));
        }

        if ($accounts->count() === 1) {
            return collect($fetch($accounts->first()->credentials, $accounts->first()));
        }

        $results = collect();
        $error = null;

        foreach ($accounts as $account) {
            try {
                $results = $results->merge($fetch($account->credentials, $account));
            } catch (\Throwable $e) {
                $error = $e;
            }
        }

        if ($results->isEmpty() && $error) {
            throw $error;
        }

        return $results;
    }

    /** @return array<int, array<string, mixed>> */
    private function repositoriesOf(string $token): array
    {
        $repos = [];

        for ($page = 1; $page <= 5; $page++) {
            $response = $this->api($token)->get(self::API.'/user/repos', [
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

        return $repos;
    }

    /** @return array<int, string> */
    private function ownersOf(string $token): array
    {
        $me = $this->api($token)->get(self::API.'/user')->throw()->json('login');
        $orgs = $this->api($token)->get(self::API.'/user/orgs', ['per_page' => 100]);

        return [$me, ...collect($orgs->successful() ? $orgs->json() : [])->pluck('login')->all()];
    }
}
