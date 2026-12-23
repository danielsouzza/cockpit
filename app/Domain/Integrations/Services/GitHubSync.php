<?php

namespace App\Domain\Integrations\Services;

use App\Models\Integration;
use App\Models\Project;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use RuntimeException;

/**
 * Configurações → "Sincronizar com o gh do Mac": traz pro Cockpit as
 * contas que o `gh` do computador tem. O container não lê o keychain do
 * host, então quem roda o `gh` é o ajudante do host (bin/cockpit-awake),
 * conversando pela pasta {github_token_dir}/sync: o Cockpit grava
 * `request`, o ajudante responde `accounts.json` e depois `status`.
 *
 * Cada conta passa pelo GitHubAccounts::connect (valida o token, mesmo
 * login só troca o token); depois os projetos são fixados pela conta que
 * enxerga o repositório, e os `claude` abertos e parados sobem de novo
 * com a lista nova.
 */
class GitHubSync
{
    /** Voltas de espera pelo ajudante (o laço dele dá uma volta a cada 2 s). */
    private const POLLS = 60;

    private const POLL_MS = 250;

    public function __construct(private GitHubAccounts $accounts) {}

    /**
     * @return array{added: list<string>, updated: list<string>, unchanged: list<string>, failed: array<string, string>, pinned: list<array{project: string, account: string}>, restarted: int}
     *
     * @throws RuntimeException ajudante fora do ar, `gh` com erro ou sem conta
     */
    public function run(): array
    {
        $found = $this->askHost();
        $before = $this->pins();
        $result = ['added' => [], 'updated' => [], 'unchanged' => [], 'failed' => []];

        foreach ($found as $login => $token) {
            $existing = Integration::query()->github()->where('external_user_id', $login)->first();

            if ($existing?->credentials === $token) {
                $result['unchanged'][] = $login;

                continue;
            }

            try {
                $this->accounts->connect($existing->name ?? "GitHub @{$login}", $token);
                $result[$existing ? 'updated' : 'added'][] = $login;
            } catch (InvalidArgumentException $e) {
                $result['failed'][$login] = $e->getMessage();
            }
        }

        $this->accounts->pinFromRemotes();
        $after = $this->pins();
        $names = Integration::query()->github()->pluck('name', 'id');

        $result['pinned'] = collect($after)
            ->filter(fn ($account, $project) => $account && $account !== ($before[$project] ?? null))
            ->map(fn ($account, $project) => ['project' => Project::find($project)->name, 'account' => $names[$account]])
            ->values()->all();

        $changed = $result['added'] || $result['updated'] || $result['pinned'];
        $result['restarted'] = $changed ? $this->accounts->refreshLiveSessions() : 0;

        return $result;
    }

    /**
     * Pede as contas ao ajudante do host.
     *
     * @return array<string, string> login → token
     */
    private function askHost(): array
    {
        $dir = rtrim(config('cockpit.github_token_dir'), '/').'/sync';
        File::ensureDirectoryExists($dir, 0700);
        File::delete(["{$dir}/status", "{$dir}/accounts.json"]);
        File::put("{$dir}/request", '');

        for ($i = 0; $i < self::POLLS && ! file_exists("{$dir}/status"); $i++) {
            Sleep::for(self::POLL_MS)->milliseconds();
        }

        $status = trim((string) @file_get_contents("{$dir}/status"));
        $raw = (string) @file_get_contents("{$dir}/accounts.json");
        // Tem os tokens de todas as contas: não fica em disco.
        File::delete(["{$dir}/request", "{$dir}/status", "{$dir}/accounts.json"]);

        if ($status === '') {
            throw new RuntimeException('O ajudante do Mac não respondeu. Rode `bin/cockpit awake install` no Mac (uma vez) e tente de novo.');
        }

        if ($status !== 'ok') {
            throw new RuntimeException('O gh do Mac respondeu: '.trim(substr($status, strlen('erro:'))));
        }

        $found = [];
        foreach (json_decode($raw, true)['hosts']['github.com'] ?? [] as $account) {
            if (! empty($account['login']) && ! empty($account['token'])) {
                $found[$account['login']] = $account['token'];
            }
        }

        if (! $found) {
            throw new RuntimeException('O gh do Mac não tem conta do github.com. Rode `gh auth login` no Mac e tente de novo.');
        }

        return $found;
    }

    /** @return array<int, ?int> projeto → conta do GitHub fixa */
    private function pins(): array
    {
        return Project::query()->userProjects()->pluck('github_integration_id', 'id')->all();
    }
}
