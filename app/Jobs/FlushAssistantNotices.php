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
 * Assistente fechado na hora de enviar: descarta, como antes (ninguém
 * ouvindo, e ele não abre sozinho por causa de aviso).
 */
class FlushAssistantNotices implements ShouldQueue
{
    use Queueable;

    public const WAIT = 4;

    private const BUFFER = 'assistant.notices.buffer';

    private const SCHEDULED = 'assistant.notices.scheduled';

    public int $tries = 1;

    /** Guarda o aviso; o primeiro da leva agenda o envio. */
    public static function add(string $notice): void
    {
        Cache::put(self::BUFFER, [...Cache::get(self::BUFFER, []), $notice], now()->addHour());

        if (Cache::add(self::SCHEDULED, true, now()->addMinute())) {
            self::dispatch()->delay(now()->addSeconds(self::WAIT));
        }
    }

    public function handle(AssistantWorkspace $assistant, SessionLiveness $liveness): void
    {
        // Libera o agendamento antes de pegar a leva: aviso que chegar agora agenda outra.
        Cache::forget(self::SCHEDULED);
        $notices = Cache::pull(self::BUFFER, []);

        $session = Project::query()->where('kind', Project::KIND_ASSISTANT)->first()?->agentSessions()->latest('id')->first();

        if ($notices === [] || ! $session || ! $liveness->isLive($session)) {
            return;
        }

        $assistant->send(self::combine($notices));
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
