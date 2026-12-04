<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\SessionLiveness;
use App\Jobs\CheckDirectWait;
use App\Models\AgentSession;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Conversa direta: o usuário está falando com o chat (ou terminal) de um
 * projeto aberto pelo Cockpit — o último prompt foi dele, não uma tarefa do
 * assistente. Enquanto isso o assistente não fala daquele projeto, nem no
 * Cockpit nem nos canais: os avisos ficam guardados (hold) e o pedido com
 * botões do Telegram não sai.
 *
 * Se o chat começa a esperar o usuário e ele não responde em
 * `cockpit.assistant.direct_wait_minutes`, CheckDirectWait avisa uma vez e
 * a conversa direta acaba. Esperando decisão (needs_input), o aviso vai ao
 * assistente, com os guardados; só terminou (awaiting_review), vai uma
 * frase pronta, sem IA, e só com a opção ligada em Configurações.
 *
 * Termina também quando o assistente manda uma tarefa ("[Cockpit #N]").
 * Prompts que o próprio Cockpit manda (continue depois do limite, executar
 * o plano aprovado) não mudam quem está conversando.
 */
class DirectConversation
{
    /** Configurações: avisar (sem IA) quando o chat terminou e o usuário não respondeu. */
    public const REMIND_FINISHED = 'assistant.remind_finished';

    public const WAITS = [AgentSession::STATUS_NEEDS_INPUT, AgentSession::STATUS_AWAITING_REVIEW];

    /** Avisos guardados não valem depois disso. */
    private const HELD_HOURS = 12;

    public function __construct(private readonly SessionLiveness $liveness) {}

    public static function minutes(): int
    {
        return max(1, (int) config('cockpit.assistant.direct_wait_minutes', 5));
    }

    public static function remindFinished(): bool
    {
        return (bool) Setting::get(self::REMIND_FINISHED, false);
    }

    public static function setRemindFinished(bool $on): void
    {
        Setting::put(self::REMIND_FINISHED, $on);
    }

    /** O usuário digitou: não é tarefa nem aviso do Cockpit, nem prompt que o Cockpit manda sozinho. */
    public static function fromUser(?string $prompt): bool
    {
        $prompt = trim((string) $prompt);

        return $prompt !== ''
            && ! str_starts_with($prompt, '[Cockpit')
            && ! in_array($prompt, ['continue', Approvals::PLAN_EXECUTE_PROMPT], true);
    }

    /**
     * Prompt novo num projeto (UserPromptSubmit), antes de salvar: do
     * usuário, começa (ou renova) a conversa direta; tarefa do assistente,
     * termina. Nos dois casos o que estava guardado perde o sentido.
     */
    public function track(AgentSession $session, ?string $hookEvent, ?string $prompt): void
    {
        if ($hookEvent !== 'UserPromptSubmit') {
            return;
        }

        if (self::fromUser($prompt)) {
            $session->direct_at = now();
            $this->forget($session);
        } elseif (str_starts_with(trim((string) $prompt), '[Cockpit #')) {
            $session->direct_at = null;
            $this->forget($session);
        }
    }

    /**
     * Mudou de status (depois de salvar): entrou numa espera na conversa
     * direta, agenda a conferência; saiu da espera (voltou a trabalhar ou
     * acabou), a espera anterior não vale mais.
     */
    public function statusChanged(AgentSession $session, ?string $previous): void
    {
        $waiting = in_array($session->status, self::WAITS, true);

        if (! $waiting) {
            if (in_array($previous, self::WAITS, true)) {
                Cache::forget(self::waitKey($session));
            }

            return;
        }

        if ($session->direct_at === null || $previous === $session->status) {
            return;
        }

        $stamp = $session->status.'@'.now()->timestamp;
        Cache::put(self::waitKey($session), $stamp, now()->addDay());
        CheckDirectWait::dispatch($session->id, $stamp)->delay(now()->addMinutes(self::minutes()));
    }

    /** Avisos deste projeto ficam pra depois: o usuário está conversando com ele. */
    public function holds(AgentSession $session): bool
    {
        return $session->direct_at !== null && $this->liveness->isLive($session);
    }

    public function hold(AgentSession $session, string $notice): void
    {
        Cache::put(self::heldKey($session), [...$this->held($session), $notice], now()->addHours(self::HELD_HOURS));
    }

    /** @return array<int, string> */
    public function held(AgentSession $session): array
    {
        return Cache::get(self::heldKey($session), []);
    }

    /** @return array<int, string> os guardados, que deixam de estar guardados */
    public function pull(AgentSession $session): array
    {
        return Cache::pull(self::heldKey($session), []);
    }

    public function forget(AgentSession $session): void
    {
        Cache::forget(self::heldKey($session));
    }

    /** A espera que a conferência agendada encontrou ainda é a mesma? */
    public static function currentWait(AgentSession $session): ?string
    {
        return Cache::get(self::waitKey($session));
    }

    public static function endWait(AgentSession $session): void
    {
        Cache::forget(self::waitKey($session));
    }

    private static function waitKey(AgentSession $session): string
    {
        return "assistant.direct-wait.{$session->id}";
    }

    private static function heldKey(AgentSession $session): string
    {
        return "assistant.held.{$session->id}";
    }
}
