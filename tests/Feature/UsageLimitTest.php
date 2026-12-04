<?php

use App\Domain\Agents\Accounts\UsageLimit;
use Carbon\CarbonImmutable;

// Quando a conta volta, a partir do aviso de limite do Claude Code. As
// mensagens são as reais que chegaram (formato não documentado).
$now = fn () => CarbonImmutable::parse('2026-12-03 14:37:02', 'UTC');

it('limite de 5h: só a hora', function () use ($now) {
    expect(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 8:40pm (UTC)", $now())->toIso8601String())->toBe('2026-12-03T20:40:00+00:00')
        ->and(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 5:30pm (America/Sao_Paulo)", $now())->toIso8601String())->toBe('2026-12-03T20:30:00+00:00');
});

it('texto depois do fuso não atrapalha', function () use ($now) {
    expect(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 7:30pm (UTC) · out of usage credits", $now())->toIso8601String())->toBe('2026-12-03T19:30:00+00:00');
});

it('limite semanal: data e hora', function () use ($now) {
    expect(UsageLimit::resetsAt("You've hit your weekly limit · resets Dec 5, 10am (UTC)", $now())->toIso8601String())->toBe('2026-12-05T10:00:00+00:00')
        ->and(UsageLimit::resetsAt("You've hit your weekly limit · resets Dec 5 at 10:15pm (UTC)", $now())->toIso8601String())->toBe('2026-12-05T22:15:00+00:00')
        ->and(UsageLimit::resetsAt("You've hit your weekly limit · resets December 5, 12am (UTC)", $now())->toIso8601String())->toBe('2026-12-05T00:00:00+00:00');
});

it('hora que já passou hoje é amanhã; data que já passou no ano é no ano que vem', function () use ($now) {
    expect(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 12am (UTC)", $now())->toIso8601String())->toBe('2026-12-04T00:00:00+00:00')
        ->and(UsageLimit::resetsAt("You've hit your 5-hour limit · resets 12pm (UTC)", $now())->toIso8601String())->toBe('2026-12-04T12:00:00+00:00')
        ->and(UsageLimit::resetsAt("You've hit your weekly limit · resets Jan 2, 9am (UTC)", $now())->toIso8601String())->toBe('2027-01-02T09:00:00+00:00');
});

it('sem conseguir ler: daqui a 5h', function () use ($now) {
    expect(UsageLimit::resetsAt('limite esquisito', $now())->toIso8601String())->toBe('2026-12-03T19:37:02+00:00')
        ->and(UsageLimit::resetsAt("You've hit your limit · resets 25pm (UTC)", $now())->toIso8601String())->toBe('2026-12-03T19:37:02+00:00')
        ->and(UsageLimit::resetsAt("You've hit your limit · resets 5pm (Marte/Base)", $now())->toIso8601String())->toBe('2026-12-03T19:37:02+00:00')
        ->and(UsageLimit::resetsAt("You've hit your limit · resets Foo 5, 10am (UTC)", $now())->toIso8601String())->toBe('2026-12-03T19:37:02+00:00');
});
