<?php

namespace App\Domain\Projects\Services;

use App\Domain\Integrations\Services\GitHubClient;
use App\Models\Project;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Botão "Gerar PR" da página do projeto/instância — push da branch atual
 * + PR no GitHub + reviewers, sem passar pelo editor. Usa a conta do
 * GitHub do projeto (Integrações → GitHub; sem conta fixa, a padrão).
 *
 * Push vai por HTTPS com o token, não pelo `origin` (que é SSH): a chave
 * SSH do host só está montada no agent-runner/code-server, não no `app`.
 * O token entra como header via GIT_CONFIG_* (env do processo), nunca na
 * URL nem no argv — não vaza em `ps` nem no reflog/config do repo.
 */
class PullRequestService
{
    private const API = 'https://api.github.com';

    public function __construct(private GitHubClient $github) {}

    /**
     * Tudo que o diálogo precisa pra abrir já preenchido.
     *
     * @return array<string, mixed>
     */
    public function context(Project $project): array
    {
        $token = $this->token($project);
        [$owner, $repo] = $this->repository($project);
        $branch = $this->currentBranch($project);

        $repoResponse = $this->api($token)->get(self::API."/repos/{$owner}/{$repo}");
        if ($repoResponse->status() === 404 || $repoResponse->status() === 403) {
            // GitHub responde 404 (não 403) pra repo privado que o token
            // não enxerga. Com várias contas, outra pode enxergar: espaço
            // sem conta fixa passa a usar ela; com conta fixa, só avisa.
            $other = $this->github->accountForRepository("{$owner}/{$repo}");
            $current = $project->githubAccount();

            if ($other && ! $other->is($current) && $project->github_integration_id === null) {
                $project->update(['github_integration_id' => $other->id]);

                return $this->context($project->fresh());
            }

            throw new RuntimeException($other && ! $other->is($current)
                ? "A conta @{$current?->external_user_id} deste espaço não tem acesso a {$owner}/{$repo}; @{$other->external_user_id} tem. Troque a conta do GitHub no terminal do espaço."
                : "O token do GitHub não tem acesso a {$owner}/{$repo}.\n".
                    'Token fine-grained: inclua esse repo (Resource owner certo) com Contents e Pull requests em Read and write. '.
                    'Ou troque por um token clássico com escopo repo em Integrações.'
            );
        }
        $repoInfo = $repoResponse->throw()->json();
        $defaultBase = $repoInfo['default_branch'] ?? 'main';

        $existing = $this->api($token)->get(self::API."/repos/{$owner}/{$repo}/pulls", [
            'head' => "{$owner}:{$branch}",
            'state' => 'open',
        ])->throw()->json()[0] ?? null;

        $me = $this->api($token)->get(self::API.'/user')->throw()->json('login');

        // /collaborators exige permissão de push no repo — sem ela (403),
        // cai pra /assignees, que lista quem pode ser atribuído (bom
        // proxy de "quem pode revisar").
        $people = $this->api($token)->get(self::API."/repos/{$owner}/{$repo}/collaborators", ['per_page' => 100]);
        if ($people->failed()) {
            $people = $this->api($token)->get(self::API."/repos/{$owner}/{$repo}/assignees", ['per_page' => 100]);
        }
        $reviewers = collect($people->successful() ? $people->json() : [])
            ->pluck('login')
            ->reject(fn ($login) => strcasecmp($login, $me) === 0)
            ->values()
            ->all();

        $bases = collect(explode("\n", trim($this->git($project, ['for-each-ref', '--format=%(refname:short)', 'refs/remotes/origin'])->output())))
            ->filter()
            ->map(fn ($ref) => Str::after($ref, 'origin/'))
            ->reject(fn ($name) => $name === 'HEAD' || $name === 'origin' || $name === $branch)
            ->push($defaultBase)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'repository' => "{$owner}/{$repo}",
            // Conta do GitHub com que o PR sai (o diálogo mostra "como @login").
            'account' => $me,
            'branch' => $branch,
            'defaultBase' => $defaultBase,
            'bases' => $bases,
            'commits' => $this->commitsAhead($project, $defaultBase),
            'uncommitted' => $this->uncommitted($project),
            'reviewers' => $reviewers,
            'existing' => $existing ? ['number' => $existing['number'], 'url' => $existing['html_url'], 'title' => $existing['title']] : null,
        ];
    }

    /**
     * Commits que a branch tem e a base não — o diálogo recarrega isso
     * ao trocar de base, pra título/descrição sugeridos baterem.
     *
     * @return array<int, string>
     */
    public function commitsAhead(Project $project, string $base): array
    {
        $ref = $this->git($project, ['rev-parse', '--verify', '--quiet', "origin/{$base}"])->successful() ? "origin/{$base}" : $base;
        $result = $this->git($project, ['log', '--format=%s', '--no-merges', "{$ref}..HEAD"]);

        return $result->successful() ? array_values(array_filter(explode("\n", trim($result->output())))) : [];
    }

    /**
     * @param  array<int, string>  $reviewers
     * @return array{number: int, url: string, reviewersError: ?string}
     */
    public function create(Project $project, string $title, ?string $body, string $base, array $reviewers, bool $draft): array
    {
        $token = $this->token($project);
        [$owner, $repo] = $this->repository($project);
        $branch = $this->currentBranch($project);

        // O push vai pra branch atual antes do PR: na base (ou na padrão do
        // repositório), os commits locais iriam direto pra ela.
        if ($branch === $base || $branch === $this->defaultBranch($project)) {
            throw new RuntimeException("O projeto está na branch {$branch}, que é a base: o PR empurraria os commits direto pra ela. Crie uma branch pro trabalho antes.");
        }

        $this->push($project, $token, $owner, $repo, $branch);

        $response = $this->api($token)->post(self::API."/repos/{$owner}/{$repo}/pulls", [
            'title' => $title,
            'body' => $body ?? '',
            'head' => $branch,
            'base' => $base,
            'draft' => $draft,
        ]);

        if ($response->failed()) {
            $details = collect($response->json('errors', []))->pluck('message')->filter()->implode('; ');
            throw new RuntimeException('GitHub recusou o PR: '.($details ?: $response->json('message', "HTTP {$response->status()}")));
        }

        $pr = $response->json();

        // PR já existe nesse ponto — falha aqui não desfaz nada, só avisa.
        $reviewersError = null;
        if ($reviewers !== []) {
            $res = $this->api($token)->post(self::API."/repos/{$owner}/{$repo}/pulls/{$pr['number']}/requested_reviewers", [
                'reviewers' => array_values($reviewers),
            ]);
            if ($res->failed()) {
                $reviewersError = 'PR criado, mas falhou ao pedir review: '.$res->json('message', "HTTP {$res->status()}");
            }
        }

        return ['number' => $pr['number'], 'url' => $pr['html_url'], 'reviewersError' => $reviewersError];
    }

    private function push(Project $project, string $token, string $owner, string $repo, string $branch): void
    {
        $result = Process::path($project->path)
            ->timeout(120)
            ->env([
                'GIT_TERMINAL_PROMPT' => '0',
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
                'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic '.base64_encode("x-access-token:{$token}"),
            ])
            ->run(['git', 'push', "https://github.com/{$owner}/{$repo}.git", "HEAD:refs/heads/{$branch}"]);

        if ($result->failed()) {
            throw new RuntimeException('Push falhou: '.trim($result->errorOutput()));
        }

        // Push foi por URL, não pelo remote — atualiza origin/<branch> e
        // o upstream à mão, senão `git status` no terminal fica dizendo
        // que a branch não tem upstream / está "ahead".
        $this->git($project, ['update-ref', "refs/remotes/origin/{$branch}", 'HEAD']);
        $this->git($project, ['branch', "--set-upstream-to=origin/{$branch}", $branch]);
    }

    private function token(Project $project): string
    {
        $account = $project->githubAccount();

        if (! $account) {
            throw new RuntimeException('GitHub não conectado — conecte em Integrações.');
        }

        return $account->credentials;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function repository(Project $project): array
    {
        $url = trim($this->git($project, ['remote', 'get-url', 'origin'])->output());

        // git@github.com:owner/repo(.git) | https://github.com/owner/repo(.git) |
        // ssh://git@github.com/owner/repo | alias do ~/.ssh/config (git@github.com-trabalho:owner/repo)
        $parsed = str_contains($url, 'github.com') ? GitHubClient::parse($url) : null;

        if (! $parsed) {
            throw new RuntimeException("Remote origin não é do GitHub: {$url}");
        }

        return $parsed;
    }

    /** Arquivos alterados e não commitados (ficariam fora do PR). */
    public function uncommitted(Project $project): int
    {
        return count(array_filter(explode("\n", $this->git($project, ['status', '--porcelain'])->output())));
    }

    /** A branch padrão do remoto (origin/HEAD), ou null se o clone não sabe. */
    private function defaultBranch(Project $project): ?string
    {
        $ref = trim($this->git($project, ['symbolic-ref', '--short', 'refs/remotes/origin/HEAD'])->output());

        return $ref === '' ? null : Str::after($ref, 'origin/');
    }

    private function currentBranch(Project $project): string
    {
        $branch = trim($this->git($project, ['branch', '--show-current'])->output());

        if ($branch === '') {
            throw new RuntimeException('HEAD destacado — faça checkout de uma branch antes de abrir PR.');
        }

        return $branch;
    }

    private function git(Project $project, array $args)
    {
        return Process::path($project->path)->run(['git', ...$args]);
    }

    private function api(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(20);
    }
}
