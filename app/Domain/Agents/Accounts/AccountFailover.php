<?php

namespace App\Domain\Agents\Accounts;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Events\ClaudeAccountSwitched;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Setting;

/**
 * A conta de um projeto bateu no limite (agent-runner detectou): marca a
 * conta como esgotada até o reset e, com a troca automática ligada,
 * passa o projeto pra próxima conta logada e livre — só aquele
 * `claude` é reiniciado, com --resume e "continue". O assistente fica
 * na principal (sem troca).
 */
class AccountFailover
{
    public const SETTING = 'claude.auto_switch';

    public function __construct(private ClaudeAccounts $accounts, private DispatchSessionService $dispatcher) {}

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public function handle(AgentSession $session, string $message): ?ClaudeAccount
    {
        $session->loadMissing('project');
        $project = $session->project;
        $from = ClaudeAccount::find($session->claude_account_id) ?? $project->claudeAccount();

        $from->update(['limited_until' => UsageLimit::resetsAt($message), 'limit_message' => mb_substr($message, 0, 255)]);

        if (! self::enabled() || $project->isAssistant()) {
            ClaudeAccountSwitched::broadcastFor($project, $from, null);

            return null;
        }

        $next = $this->next($from);
        ClaudeAccountSwitched::broadcastFor($project, $from, $next);

        if (! $next) {
            return null;
        }

        $project->update(['claude_account_id' => $next->id]);
        $this->dispatcher->spawn($session, 'continue', restart: true);

        return $next;
    }

    /** Próxima conta logada e fora do limite: a principal primeiro, depois por nome. */
    private function next(ClaudeAccount $from): ?ClaudeAccount
    {
        $loggedIn = collect($this->accounts->all())->where('logged_in', true)->pluck('id');

        return ClaudeAccount::query()
            ->whereKeyNot($from->id)
            ->whereIn('id', $loggedIn)
            ->orderByDesc('is_primary')->orderBy('name')
            ->get()
            ->first(fn (ClaudeAccount $a) => ! $a->isLimited());
    }
}
