<?php

namespace App\Jobs;

use App\Domain\Agents\Services\SessionLiveness;
use App\Domain\Assistant\AssistantWorkspace;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Avisos do Cockpit ao assistente, juntos: o primeiro agenda este job para
 * daqui a WAIT segundos; os que chegam até lá entram na mesma mensagem.
 * Cada mensagem é um turno dele, e cada turno relê a conversa inteira.
 *
 * Assistente fechado (ou o envio falhou): os avisos ficam guardados e saem
 * quando ele abrir (DispatchSessionService::ensureSpawned agenda). Ele não
 * abre sozinho por causa de aviso. Guardado há mais de KEEP_HOURS não vale.
 */
class FlushAssistantNotices implements ShouldQueue
{
    use Queueable;

    public const WAIT = 4;

    private const BUFFER = 'assistant.notices.buffer';

    private const SCHEDULED = 'assistant.notices.scheduled';

    public const KEEP_HOURS = 12;

    public int $tries = 1;

    /** Guarda o aviso; o primeiro da leva agenda o envio. */
    public static function add(string $notice): void
    {
        self::keep([['at' => now()->timestamp, 'text' => $notice]]);
        self::schedule();
    }

    /** Agenda o envio do que estiver guardado (uma leva por vez). */
    public static function schedule(): void
    {
        if (Cache::get(self::BUFFER, []) !== [] && Cache::add(self::SCHEDULED, true, now()->addMinute())) {
            self::dispatch()->delay(now()->addSeconds(self::WAIT));
        }
    }

    public function handle(AssistantWorkspace $assistant, SessionLiveness $liveness): void
    {
        // Libera o agendamento antes de pegar a leva: aviso que chegar agora agenda outra.
        Cache::forget(self::SCHEDULED);
        $since = now()->subHours(self::KEEP_HOURS)->timestamp;
        // Pela hora: a leva que falhou volta pro buffer depois do que chegou no meio.
        $notices = collect(Cache::pull(self::BUFFER, []))->filter(fn (array $n) => $n['at'] >= $since)->sortBy('at')->values()->all();

        if ($notices === []) {
            return;
        }

        $session = Project::query()->where('kind', Project::KIND_ASSISTANT)->first()?->agentSessions()->latest('id')->first();

        if (! $session || ! $liveness->isLive($session) || ! $assistant->send(self::combine(array_column($notices, 'text')))) {
            self::keep($notices);
        }
    }

    /** @param  array<int, array{at: int, text: string}>  $notices */
    private static function keep(array $notices): void
    {
        Cache::put(self::BUFFER, [...Cache::get(self::BUFFER, []), ...$notices], now()->addHours(self::KEEP_HOURS));
    }

    /** Um aviso sai como sempre; vários, numerados numa mensagem só. */
    public static function combine(array $notices): string
    {
        if (count($notices) === 1) {
            return $notices[0];
        }

        $items = array_map(fn ($n, $i) => ($i + 1).'. '.preg_replace('/^\[Cockpit\]\s*/', '', $n), $notices, array_keys($notices));

        return '[Cockpit] '.count($notices)." avisos:\n".implode("\n", $items);
    }
}
