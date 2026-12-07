<?php

namespace App\Domain\Integrations\Services;

use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Projects\Services\MonorepoService;
use App\Models\AgentSession;
use App\Models\Integration;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use Throwable;

/**
 * Contas do GitHub: várias conectadas ao mesmo tempo (ex.: pessoal e
 * trabalho), uma por login. Uma é a padrão (Integration::defaultGitHub)
 * — projetos sem conta fixa, o assistente e o editor embutido (um
 * processo pra todas as pastas, então uma conta só) usam ela. Cada
 * projeto pode fixar a sua: vira a conta ativa do `gh` e o helper de
 * credencial do git no `claude` (que recebe todas as contas), e o token
 * do PR pela tela.
 */
class GitHubAccounts
{
    public function __construct(
        private GitHubEditorAuthService $editor,
        private GitHubClient $github,
        private DispatchSessionService $dispatcher,
        private ClaudeAccounts $claudeAccounts,
        private MonorepoService $monorepo,
    ) {}

    /**
     * Valida o token e grava a conta. Mesmo login de uma conta já
     * conectada só troca o token dela. Com mais de uma conta, fixa nos
     * projetos a conta que enxerga o repo deles (pinFromRemotes).
     *
     * @throws InvalidArgumentException token recusado pelo GitHub (nada é gravado)
     */
    public function connect(string $name, string $token): Integration
    {
        try {
            $login = $this->editor->login($token);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }

        $account = Integration::updateOrCreate(
            ['driver' => 'github', 'external_user_id' => $login],
            ['name' => $name, 'credentials' => $token],
        );

        if (Integration::defaultGitHub()?->is($account)) {
            $this->editor->syncToEditor($token);
        }

        if (Integration::query()->github()->count() > 1) {
            $this->pinFromRemotes();
        }

        return $account;
    }

    /** Remove a conta; se era a padrão, o editor passa pra nova padrão. */
    public function disconnect(Integration $account): void
    {
        $wasDefault = Integration::defaultGitHub()?->is($account);

        $account->delete(); // projetos com ela voltam pra padrão (nullOnDelete)

        if ($wasDefault) {
            Setting::put(Integration::GITHUB_DEFAULT_SETTING, null);
            $this->editor->syncToEditor(Integration::defaultGitHub()?->credentials);
        }
    }

    /** Torna $account a conta padrão (editor embutido, projetos sem conta fixa). */
    public function makeDefault(Integration $account): void
    {
        Setting::put(Integration::GITHUB_DEFAULT_SETTING, $account->id);
        $this->editor->syncToEditor($account->credentials);
    }

    /**
     * Projetos sem conta fixa cujo `origin` a padrão não enxerga ganham a
     * conta que enxerga — quem já tinha projetos e conectou uma segunda
     * conta não precisa escolher um por um.
     *
     * @return int quantos projetos foram fixados
     */
    public function pinFromRemotes(): int
    {
        $default = Integration::defaultGitHub();
        $pinned = 0;

        $projects = Project::query()->userProjects()->whereNull('github_integration_id')->whereNull('parent_project_id')->get();

        foreach ($projects as $project) {
            $repository = $this->githubRepository($project);

            if (! $repository) {
                continue;
            }

            $account = rescue(fn () => $this->github->accountForRepository($repository), null, false);

            if ($account && ! $account->is($default)) {
                $project->update(['github_integration_id' => $account->id]);
                $pinned++;
            }
        }

        return $pinned;
    }

    /**
     * "owner/repo" do GitHub do `origin` do projeto. Espaço monorepo (sem
     * `.git` na raiz): o do primeiro repositório de dentro que é do GitHub.
     */
    private function githubRepository(Project $project): ?string
    {
        $paths = $this->monorepo->isMonorepo($project)
            ? array_map(fn ($name) => rtrim($project->path, '/')."/{$name}", $this->monorepo->repoNames($project))
            : [$project->path];

        foreach ($paths as $path) {
            $remote = trim(rescue(fn () => Process::path($path)->run(['git', 'remote', 'get-url', 'origin'])->output(), '', false));
            $parsed = str_contains($remote, 'github') ? GitHubClient::parse($remote) : null;

            if ($parsed) {
                return "{$parsed[0]}/{$parsed[1]}";
            }
        }

        return null;
    }

    /**
     * Fixa a conta do GitHub do projeto (null = padrão). Se o `claude`
     * dele (ou de uma instância que herda a conta) está aberto e o token
     * muda, sobe de novo continuando a conversa — mesmas regras da conta
     * do Claude (ClaudeAccounts::assign). Instância respondendo agora não
     * é interrompida: pega a conta nova no próximo início.
     *
     * @return string 'switched' | 'saved' (sem terminal aberto, ou a conta efetiva não mudou) | 'busy' (rodando, sem $force)
     */
    public function assign(Project $project, ?Integration $account, bool $force = false): string
    {
        $live = $this->claudeAccounts->liveSessions();
        [$session, $isLive, $running] = $this->sessionState($project, $live);

        if ($running && ! $force) {
            return 'busy';
        }

        // Instâncias sem conta própria herdam a do principal.
        $heirs = $project->instances()->whereNull('github_integration_id')->get();
        $before = [$project->id => $project->githubAccount()?->id] + $heirs->mapWithKeys(fn (Project $i) => [$i->id => $i->githubAccount()?->id])->all();

        $project->update(['github_integration_id' => $account?->id]);

        $result = 'saved';

        if ($isLive && $before[$project->id] !== $project->fresh()->githubAccount()?->id) {
            $this->dispatcher->spawn($session, $running ? 'continue' : null, restart: true);
            $result = 'switched';
        }

        foreach ($heirs as $instance) {
            [$heirSession, $heirLive, $heirRunning] = $this->sessionState($instance, $live);

            if ($heirLive && ! $heirRunning && $before[$instance->id] !== $instance->fresh()->githubAccount()?->id) {
                $this->dispatcher->spawn($heirSession, null, restart: true);
            }
        }

        return $result;
    }

    /**
     * Contas mudaram (Sincronizar): os `claude` abertos e parados sobem de
     * novo, continuando a conversa, pra ver a lista nova. O que está
     * respondendo e o do assistente pegam no próximo início.
     *
     * @return int quantos subiram de novo
     */
    public function refreshLiveSessions(): int
    {
        $restarted = 0;

        foreach ($this->claudeAccounts->liveSessions() as $id) {
            $session = AgentSession::with('project')->find($id);

            if (! $session?->project || $session->project->isAssistant() || AssistantTurn::projectBusy($session->project, $session)) {
                continue;
            }

            $this->dispatcher->spawn($session, null, restart: true);
            $restarted++;
        }

        return $restarted;
    }

    /**
     * @param  array<int, string>  $live
     * @return array{0: ?AgentSession, 1: bool, 2: bool} sessão mais recente, viva, respondendo agora
     */
    private function sessionState(Project $project, array $live): array
    {
        $session = $project->agentSessions()->latest('id')->first();
        $isLive = $session && in_array((string) $session->id, $live, true);
        $running = $isLive && AssistantTurn::projectBusy($project, $session);

        return [$session, $isLive, $running];
    }
}
