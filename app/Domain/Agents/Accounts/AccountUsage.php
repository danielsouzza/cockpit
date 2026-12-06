<?php

namespace App\Domain\Agents\Accounts;

use App\Domain\Agents\ContextCompaction;
use App\Jobs\CompactSession;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Uso das contas (janelas de 5h e semanal), que o Claude Code manda no
 * rate_limit_event e o agent-runner repassa — o mesmo que o painel de uso
 * da extensão do VSCode mostra.
 *
 * Trocar de conta regrava a conversa inteira na conta nova (o cache do
 * prompt é por conta). Então, quando uma conta chega perto do fim
 * (cockpit.context.precompact_at), as conversas grandes dela compactam
 * ainda nela, com o cache quente (ler custa 0,1x): na troca, sobra só o
 * resumo pra regravar. Uma vez por sessão e janela; no meio de um turno,
 * espera o turno acabar (afterTurn).
 */
class AccountUsage
{
    public function __construct(private ClaudeAccounts $accounts) {}

    /** @param  array<string, mixed>  $usage  {status?, five_hour?, seven_day?} */
    public function record(AgentSession $session, array $usage): ClaudeAccount
    {
        $session->loadMissing('project');
        $account = ClaudeAccount::find($session->claude_account_id) ?? $session->project->claudeAccount();

        // Só a janela que veio muda (o CLI antigo manda uma por vez).
        $windows = Arr::only($usage, ClaudeAccount::WINDOWS);
        $account->update(['usage' => [...($account->usage ?? []), ...$windows], 'usage_at' => now()]);

        $this->compactBeforeSwitch($account);

        return $account;
    }

    /** Sessões vivas desta conta com conversa grande: compacta agora (ociosa) ou no fim do turno. */
    public function compactBeforeSwitch(ClaudeAccount $account): void
    {
        if (! ContextCompaction::enabled()) {
            return;
        }

        $window = $account->nearEndWindow();
        if ($window === null) {
            return;
        }

        $sessions = AgentSession::query()
            ->where('claude_account_id', $account->id)
            ->where('context_tokens', '>=', (int) config('cockpit.context.precompact_min'))
            ->get();

        if ($sessions->isEmpty()) {
            return;
        }

        $live = $this->accounts->liveSessions();
        $until = Carbon::createFromTimestamp($window);

        foreach ($sessions as $session) {
            if (! in_array((string) $session->id, $live, true) || ! Cache::add("precompact.{$session->id}.{$window}", true, $until)) {
                continue;
            }

            if (self::busy($session)) {
                Cache::put(self::pendingKey($session), true, $until);

                continue;
            }

            CompactSession::dispatch($session->id);
        }
    }

    /** Fim de turno (hook Stop): a compactação que esperava o turno acabar sai agora. */
    public static function afterTurn(AgentSession $session): void
    {
        if (! self::busy($session) && Cache::pull(self::pendingKey($session)) && ContextCompaction::enabled()) {
            CompactSession::dispatch($session->id);
        }
    }

    public static function busy(AgentSession $session): bool
    {
        return in_array($session->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true);
    }

    private static function pendingKey(AgentSession $session): string
    {
        return "precompact.pending.{$session->id}";
    }
}
