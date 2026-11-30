<?php

namespace App\Domain\Agents\Accounts;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * "You've hit your 5-hour limit · resets 5:30pm (UTC)" → quando libera.
 * Formato não documentado: sem conseguir ler, assume 5h.
 */
class UsageLimit
{
    public static function resetsAt(string $message, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();

        if (preg_match('/resets\s+(.+?)\s*\(([^)]+)\)\s*$/iu', trim($message), $m)) {
            try {
                // A partir de "agora" no fuso do aviso: "5:30pm" ajusta só a hora;
                // "Dec 3, 5pm" (limite semanal) ajusta data e hora.
                $at = $now->setTimezone(new \DateTimeZone(trim($m[2])))->modify(trim(str_replace([' at ', ','], ' ', $m[1])));

                if ($at === false) {
                    throw new \RuntimeException('Horário ilegível.');
                }

                // Só hora ("5:30pm"): se já passou hoje, é amanhã.
                if ($at->lessThanOrEqualTo($now)) {
                    $at = $at->addDay();
                }

                return $at->utc();
            } catch (Throwable) {
                // cai no padrão
            }
        }

        return $now->addHours(5)->utc();
    }
}
