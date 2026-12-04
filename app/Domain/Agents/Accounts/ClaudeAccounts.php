<?php

namespace App\Domain\Agents\Accounts;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantTurn;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Project;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Contas do Claude Code: várias logadas ao mesmo tempo, uma principal
 * (assistente, projetos novos, quem não fixou conta) e conta por
 * projeto. Login e pastas ficam no agent-runner (accounts.mjs); aqui só
 * nome, principal e quem usa o quê.
 */
class ClaudeAccounts
{
    public function __construct(private DispatchSessionService $dispatcher) {}

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        ClaudeAccount::primary(); // garante a default no primeiro uso

        return ClaudeAccount::query()->withCount('projects')->orderByDesc('is_primary')->orderBy('name')->get()
            ->map(fn (ClaudeAccount $a) => [
                'id' => $a->id,
                'slug' => $a->slug,
                'name' => $a->name,
                'is_primary' => $a->is_primary,
                'is_default' => $a->isDefault(),
                'limited_until' => $a->isLimited() ? $a->limited_until->toIso8601String() : null,
                // Uso das janelas de 5h e semanal (rate_limit_event), as que ainda valem.
                'usage' => $a->currentUsage() ?: null,
                // Espaços fixados nesta conta (os sem conta seguem a principal).
                'projects_count' => $a->projects_count,
                ...$this->status($a),
            ])->all();
    }

    public function create(string $name): ClaudeAccount
    {
        $base = Str::slug($name) ?: 'conta';
        $slug = $base;
        for ($i = 2; ClaudeAccount::where('slug', $slug)->exists() || $slug === ClaudeAccount::DEFAULT; $i++) {
            $slug = "{$base}-{$i}";
        }

        return ClaudeAccount::create(['slug' => Str::limit($slug, 40, ''), 'name' => $name]);
    }

    public function startLogin(ClaudeAccount $account): void
    {
        $this->runner()->post("/accounts/{$account->slug}/login")->throw();
    }

    public function stopLogin(ClaudeAccount $account): void
    {
        $this->runner()->post("/accounts/{$account->slug}/login/stop");
    }

    /**
     * Troca a principal e já leva junto quem a segue (o assistente e os
     * projetos sem conta fixa) com o `claude` aberto: ocioso reabre agora
     * (--resume); no meio de uma resposta, reabre quando o turno acabar
     * (restart_pending). Parado por limite fica com o AccountFailover
     * (resumeWaiting), que continua de onde parou.
     *
     * @return array{switched: int, pending: int}
     */
    public function makePrimary(ClaudeAccount $account): array
    {
        ClaudeAccount::query()->where('is_primary', true)->update(['is_primary' => false]);
        $account->update(['is_primary' => true]);

        return $this->moveFollowers();
    }

    /**
     * Conta do assistente: a primeira logada e livre, a principal primeiro
     * (principal no limite ou deslogada: a próxima por nome); nenhuma
     * livre, a principal. Calculada sempre: nenhuma troca o prende numa
     * conta. Com a troca automática desligada, sempre a principal.
     */
    public function forAssistant(): ClaudeAccount
    {
        $primary = ClaudeAccount::primary();

        return AccountFailover::enabled() ? ($this->freeAccounts()->first() ?? $primary) : $primary;
    }

    /**
     * Logadas e fora do limite, a principal primeiro, depois por nome.
     *
     * @return Collection<int, ClaudeAccount>
     */
    public function freeAccounts(): Collection
    {
        return ClaudeAccount::query()->orderByDesc('is_primary')->orderBy('name')->get()
            ->filter(fn (ClaudeAccount $a) => ! $a->isLimited() && $this->status($a)['logged_in'] === true)
            ->values();
    }

    /** @return array{switched: int, pending: int} */
    private function moveFollowers(): array
    {
        $moved = ['switched' => 0, 'pending' => 0];
        $live = $this->liveSessions();

        AgentSession::query()->whereIn('id', $live)->whereNull('limited_at')->with('project.parent')->get()
            ->filter(fn (AgentSession $s) => $s->project && $this->followsPrimary($s->project) && $s->claude_account_id !== $s->project->claudeAccount()->id)
            ->each(function (AgentSession $session) use (&$moved) {
                if (in_array($session->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true)) {
                    $session->update(['restart_pending' => true]);
                    $moved['pending']++;

                    return;
                }

                $this->dispatcher->spawn($session, restart: true);
                $moved['switched']++;
            });

        return $moved;
    }

    private function followsPrimary(Project $project): bool
    {
        return $project->isAssistant() || ($project->claude_account_id === null && $project->parent?->claude_account_id === null);
    }

    public function remove(ClaudeAccount $account): void
    {
        if ($account->isDefault()) {
            throw new RuntimeException('A conta atual (~/.claude) não pode ser removida.');
        }
        if ($account->is_primary) {
            throw new RuntimeException('Escolha outra conta como principal antes de remover esta.');
        }

        $this->runner()->delete("/accounts/{$account->slug}");
        $account->delete(); // projetos com ela voltam pra principal (nullOnDelete)
    }

    /**
     * Fixa a conta do projeto (null = principal) e, se o `claude` dele
     * está aberto, sobe de novo com a conta nova continuando a conversa.
     * Rodando no meio de uma resposta: só com $force (interrompe) e manda
     * "continue".
     *
     * @return string 'switched' | 'saved' (sem terminal aberto) | 'busy' (rodando, sem $force)
     */
    public function assign(Project $project, ?ClaudeAccount $account, bool $force = false): string
    {
        $session = $project->agentSessions()->latest('id')->first();
        $live = $session && in_array((string) $session->id, $this->liveSessions(), true);
        // Trabalhando: turno, pedido ou tarefa em subagente (morre no reinício).
        $running = $live && AssistantTurn::projectBusy($project, $session);

        if ($running && ! $force) {
            return 'busy';
        }

        $project->update(['claude_account_id' => $account?->id]);

        if (! $live || $session->claude_account_id === $project->fresh()->claudeAccount()->id) {
            return $live ? 'switched' : 'saved';
        }

        $this->dispatcher->spawn($session, $running ? 'continue' : null, restart: true);

        return 'switched';
    }

    /** @return array{logged_in: ?bool, email: ?string, organization: ?string} */
    private function status(ClaudeAccount $account): array
    {
        try {
            $data = $this->runner()->get("/accounts/{$account->slug}")->throw()->json();

            return ['logged_in' => (bool) ($data['logged_in'] ?? false), 'email' => $data['email'] ?? null, 'organization' => $data['organization'] ?? null];
        } catch (Throwable) {
            return ['logged_in' => null, 'email' => null, 'organization' => null];
        }
    }

    /** @return array<int, string> ids das sessões com `claude` vivo no agent-runner */
    public function liveSessions(): array
    {
        try {
            return array_map('strval', $this->runner()->get('/sessions')->json('live', []));
        } catch (Throwable) {
            return [];
        }
    }

    private function runner(): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))
            ->baseUrl(config('cockpit.agent_runner_url'))
            ->connectTimeout(2)
            ->timeout(10);
    }
}
