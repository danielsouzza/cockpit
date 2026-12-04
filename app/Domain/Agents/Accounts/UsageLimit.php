<?php

namespace App\Domain\Agents\Accounts;

use Carbon\CarbonImmutable;
use DateTimeZone;
use Throwable;

/**
 * Quando a conta volta, a partir do aviso de limite do Claude Code.
 * Formatos vistos (não documentados):
 *   "You've hit your 5-hour limit · resets 5:30pm (UTC)"
 *   "You've hit your 5-hour limit · resets 7:30pm (UTC) · out of usage credits"
 *   "You've hit your weekly limit · resets Dec 5, 10am (UTC)"
 * Sem conseguir ler, assume 5h.
 */
class UsageLimit
{
    private const WHEN = '/resets\s+(?:(?<month>(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*)\s+(?<day>\d{1,2}),?\s+(?:at\s+)?)?(?<hour>\d{1,2})(?::(?<minute>\d{2}))?\s*(?<ampm>am|pm)\s*\((?<tz>[^)]+)\)/iu';

    public static function resetsAt(string $message, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();

        try {
            if (preg_match(self::WHEN, $message, $m) && ($at = self::at($m, $now)) !== null) {
                return $at->utc();
            }
        } catch (Throwable) {
            // fuso desconhecido: cai no padrão
        }

        return $now->addHours(5)->utc();
    }

    /** @param  array<string, string>  $m */
    private static function at(array $m, CarbonImmutable $now): ?CarbonImmutable
    {
        $hour = (int) $m['hour'];
        $minute = (int) ($m['minute'] ?? 0);

        if ($hour < 1 || $hour > 12 || $minute > 59) {
            return null;
        }

        $hour = $hour % 12 + (strtolower($m['ampm']) === 'pm' ? 12 : 0);
        $local = $now->setTimezone(new DateTimeZone(trim($m['tz'])));

        if (($m['month'] ?? '') === '') {
            // Só hora: hoje; se já passou, amanhã.
            $at = $local->setTime($hour, $minute);

            return $at->lessThanOrEqualTo($now) ? $at->addDay() : $at;
        }

        // Data e hora: este ano; se já passou, o que vem.
        $at = $local->setDate($local->year, self::month($m['month']), (int) $m['day'])->setTime($hour, $minute);

        return $at->lessThanOrEqualTo($now) ? $at->addYear() : $at;
    }

    /** O regex só deixa passar nome de mês: "Dec", "December". */
    private static function month(string $name): int
    {
        return array_search(strtolower(substr($name, 0, 3)), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true) + 1;
    }
}
