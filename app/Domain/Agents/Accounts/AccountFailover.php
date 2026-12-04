<?php

namespace App\Domain\Agents\Accounts;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Events\AssistantReplied;
use App\Events\ClaudeAccountSwitched;
use App\Jobs\NotifyAssistant;
use App\Models\AgentSession;
use App\Models\AssistantTask;
use App\Models\ClaudeAccount;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * A conta de uma sessão bateu no limite (agent-runner detectou): marca a
 * conta como esgotada até o reset e, com a troca automática ligada, passa
 * a sessão pra próxima conta logada e livre — só aquele `claude` é
 * reiniciado, com --resume e "continue".
 *
 * - Projeto: a conta nova fica gravada nele.
 * - Assistente: não grava conta; ele segue ClaudeAccounts::forAssistant.
 * - Sem conta livre: a sessão fica esperando (limited_at) e volta sozinha
 *   quando uma conta libera (resumeWaiting: agendador, "Liberar", troca
 *   de principal). O assistente parado avisa pelo canal de onde veio a
 *   mensagem, uma vez.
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
            // Repetido: não avisa de novo, mas quem segue na conta limitada
            // volta a esperar (um prompt novo pode ter tirado da espera; sem
            // isso, ninguém o traria de volta). Com conta livre, o agendador
            // leva pra ela no minuto seguinte. Já esperando, a hora da parada fica.
            if ($session->limited_at === null) {
                $session->update(['limited_at' => now()]);
            }

            return null;
        }

        $from->update(['limited_until' => UsageLimit::resetsAt($message), 'limit_message' => mb_substr($message, 0, 255)]);

        $next = $project->isAssistant() ? $this->freeAccountFor($session) : (self::enabled() ? $this->next() : null);
        ClaudeAccountSwitched::broadcastFor($project, $from, $next);

        if (! $project->isAssistant()) {
            $this->tellAssistant($session, $from, $next);
        }

        if (! $next) {
            // Primeira vez que para: espera conta e, se for o assistente,
            // avisa pelo canal (o aviso de limite chega várias vezes).
            if ($session->limited_at === null) {
                $session->update(['limited_at' => now()]);

                if ($project->isAssistant()) {
                    $this->tellChannels($session);
                }
            }

            return null;
        }

        $this->resume($session, $next);

        return $next;
    }

    /**
     * Sessões paradas por limite voltam na conta que estiver livre,
     * continuando. Agendador (a cada minuto), "Liberar" e troca de
     * principal chamam.
     *
     * @return int quantas voltaram
     */
    public function resumeWaiting(): int
    {
        $resumed = 0;

        foreach (AgentSession::query()->whereNotNull('limited_at')->with('project.parent')->get() as $session) {
            if (! $session->project) {
                $session->update(['limited_at' => null]);

                continue;
            }

            $account = $this->freeAccountFor($session);
            if (! $account) {
                continue;
            }

            if (! $session->project->isAssistant() && $session->limited_at->lt(now()->subMinutes((int) config('cockpit.resume_auto_within')))) {
                $this->askToResume($session, $account);

                continue;
            }

            $this->resume($session, $account);
            $resumed++;

            if (! $session->project->isAssistant()) {
                NotifyAssistant::dispatch($session->id, 'limit', null, "O projeto {$session->project->name} voltou na conta {$account->name}, continuando o trabalho de onde parou no limite. Avise em uma frase.");
            }
        }

        return $resumed;
    }

    /**
     * Parado há tempo (cache vencido): voltar sozinho regravaria a conversa
     * inteira e seguiria um trabalho talvez abandonado. O assistente
     * pergunta ao usuário, uma vez por parada; a sessão segue esperando até
     * um prompt novo (IngestAgentEventService) ou a volta pela tela.
     */
    private function askToResume(AgentSession $session, ClaudeAccount $account): void
    {
        if (! Cache::add("claude.ask-resume.{$session->id}.{$session->limited_at->timestamp}", true, now()->addDays(7))) {
            return;
        }

        $name = $session->project->name;
        $since = $session->limited_at->setTimezone(config('app.timezone'))->format('H:i');
        $tasks = AssistantTask::query()->where('project_id', $session->project_id)->whereNot('status', AssistantTask::STATUS_DONE)->pluck('id');
        $open = $tasks->isEmpty() ? '' : ' (tarefa '.$tasks->map(fn ($id) => "#{$id}")->join(', ').' aberta)';
        $switch = $session->project->claudeAccount()->id === $account->id ? '' : " antes troque a conta dele pra {$account->name} (trocar_conta) e";

        NotifyAssistant::dispatch($session->id, 'limit', null, "O projeto {$name} parou no limite de uso às {$since}{$open} e a conta {$account->name} já liberou. Ele não voltou sozinho: parado há mais de "
            .config('cockpit.resume_auto_within')." min, voltar relê a conversa inteira. Pergunte ao usuário em uma frase se retoma; se sim,{$switch} mande \"continue de onde parou\" (send_instruction).");
    }

    /** Conta livre pra esta sessão voltar, ou null. */
    private function freeAccountFor(AgentSession $session): ?ClaudeAccount
    {
        $project = $session->project;

        if ($project->isAssistant()) {
            $account = $this->accounts->forAssistant();

            return $account->isLimited() ? null : $account;
        }

        $own = $project->claudeAccount();
        if (! $own->isLimited()) {
            return $own;
        }

        return self::enabled() ? $this->next() : null;
    }

    private function resume(AgentSession $session, ClaudeAccount $account): void
    {
        $project = $session->project;

        // Projeto: a conta nova fica gravada nele. O assistente nunca entra
        // aqui: a conta dele já é a calculada (forAssistant).
        if ($project->claudeAccount()->id !== $account->id) {
            $project->update(['claude_account_id' => $account->id]);
        }

        $session->update(['limited_at' => null]);
        $this->dispatcher->spawn($session, self::resumePrompt($session), restart: true);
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

    /**
     * O assistente parado não responde: o Cockpit responde por ele, pelo
     * canal de onde veio a mensagem (ForwardReplyToChannels, pelo prompt
     * do turno). Do Cockpit, a tela já mostra a troca de conta.
     */
    private function tellChannels(AgentSession $session): void
    {
        $first = ClaudeAccount::query()->whereNotNull('limited_until')->orderBy('limited_until')->get()
            ->first(fn (ClaudeAccount $a) => $a->isLimited());
        $when = $first
            ? 'Volto às '.$first->limited_until->setTimezone(config('app.timezone'))->format('H:i')." (conta {$first->name}), ou antes, se você liberar uma conta em Configurações."
            : 'Volto quando você liberar uma conta em Configurações.';

        AssistantReplied::dispatch("todas as contas do Claude estão no limite. {$when}", $session->summary);
    }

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

    /**
     * Próxima conta logada e fora do limite, por folga (byHeadroom). A que
     * acabou de bater no limite já está marcada e fica fora.
     */
    private function next(): ?ClaudeAccount
    {
        return self::byHeadroom($this->accounts->freeAccounts())->first();
    }
}
