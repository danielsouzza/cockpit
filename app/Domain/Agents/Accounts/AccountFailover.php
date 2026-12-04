<?php

namespace App\Domain\Agents\Accounts;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Events\ClaudeAccountSwitched;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\ClaudeAccount;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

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

        // O mesmo limite chega mais de uma vez (o aviso do CLI se repete):
        // conta uma vez, senão o assistente ganha um turno a mais por cópia.
        if (! Cache::add('claude.limit.'.md5("{$session->id}|{$from->id}|{$message}"), true, now()->addMinutes(2))) {
            return null;
        }

        $from->update(['limited_until' => UsageLimit::resetsAt($message), 'limit_message' => mb_substr($message, 0, 255)]);

        // O assistente também troca: continua o que estava respondendo na conta nova.
        $next = self::enabled() ? $this->next($from) : null;
        ClaudeAccountSwitched::broadcastFor($project, $from, $next);

        if (! $project->isAssistant()) {
            $this->tellAssistant($session, $from, $next);
        }

        if (! $next) {
            return null;
        }

        $project->update(['claude_account_id' => $next->id]);
        $this->dispatcher->spawn($session, self::resumePrompt($session), restart: true);

        return $next;
    }

    /**
     * "continue" pra voltar de onde parou. No assistente, com a marca do
     * canal da pergunta que ficou no meio ("(WhatsApp) …"): a resposta segue
     * o prompt do turno, e um "continue" puro ficaria só no Cockpit.
     */
    public static function resumePrompt(AgentSession $session): string
    {
        $origin = $session->project->isAssistant() ? TurnOrigin::parse($session->summary) : null;

        return $origin?->kind === TurnOrigin::REPLY ? TurnOrigin::mark($origin->channel).'continue de onde parou' : 'continue';
    }

    /** O orquestrador fica sabendo — e pode trocar a conta ele mesmo (trocar_conta). */
    private function tellAssistant(AgentSession $session, ClaudeAccount $from, ?ClaudeAccount $next): void
    {
        $until = $from->limited_until?->setTimezone(config('app.timezone'))->format('H:i');
        $name = $session->project->name;

        NotifyAssistant::dispatch($session->id, 'limit', null, $next
            ? "O projeto {$name} bateu no limite de uso da conta {$from->name} e passou pra conta {$next->name}, continuando o trabalho. Avise em uma frase."
            : "O projeto {$name} bateu no limite de uso da conta {$from->name} e parou (volta às {$until}). Avise em uma frase; se houver outra conta livre, você pode trocar com trocar_conta.");
    }

    /** Próxima conta logada e fora do limite: a principal primeiro, depois por nome. */
    /**
     * Ordem de troca: cada troca regrava a conversa inteira na conta nova,
     * então evita a conta quase no fim (cockpit.context.precompact_at),
     * que logo obrigaria outra troca. Entre as com folga, a principal, depois
     * a de menos uso, depois o nome; uso desconhecido conta como folga.
     *
     * @param  Collection<int, ClaudeAccount>  $accounts
     * @return Collection<int, ClaudeAccount>
     */
    public static function byHeadroom(Collection $accounts): Collection
    {
        return $accounts->sortBy([
            fn (ClaudeAccount $a, ClaudeAccount $b) => ($a->nearEndWindow() !== null) <=> ($b->nearEndWindow() !== null),
            fn (ClaudeAccount $a, ClaudeAccount $b) => $b->is_primary <=> $a->is_primary,
            fn (ClaudeAccount $a, ClaudeAccount $b) => $a->usedShare() <=> $b->usedShare(),
            fn (ClaudeAccount $a, ClaudeAccount $b) => strcmp($a->name, $b->name),
        ])->values();
    }

    private function next(ClaudeAccount $from): ?ClaudeAccount
    {
        $loggedIn = collect($this->accounts->all())->where('logged_in', true)->pluck('id');

        return self::byHeadroom(ClaudeAccount::query()
            ->whereKeyNot($from->id)
            ->whereIn('id', $loggedIn)
            ->get()
            ->reject(fn (ClaudeAccount $a) => $a->isLimited()))
            ->first();
    }
}
