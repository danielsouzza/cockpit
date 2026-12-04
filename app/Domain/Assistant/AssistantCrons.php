<?php

namespace App\Domain\Assistant;

use App\Models\Setting;

/**
 * Crons que o assistente criou (CronCreate do Claude Code), como o hook
 * relata (cockpit-hook.php, PostToolUse). O cron vive só no processo dele:
 * o Cockpit acompanha pra nenhum ficar órfão disparando (cada disparo é um
 * turno inteiro) — o dock mostra com Parar, o aviso de tarefa concluída
 * manda apagar o que a acompanhava, e a lista zera quando o processo morre
 * ou é reaberto (os crons morreram junto).
 *
 * O Claude Code expira o recorrente em 7 dias e apaga o de uma vez só
 * depois de disparar; aqui somem do mesmo jeito.
 */
class AssistantCrons
{
    private const SETTING = 'assistant.crons';

    public const MAX_AGE_DAYS = 7;

    /** O de uma vez só some este tanto depois da hora (se o disparo não foi visto). */
    private const ONE_SHOT_GRACE_MINUTES = 10;

    /** O summary do turno vem cortado nisto (cockpit-hook.php, buildRunningEvent). */
    private const SUMMARY_CHARS = 500;

    /** @param  array{action: string, id: string, cron?: ?string, prompt?: ?string, recurring?: ?bool, human?: ?string, next_fire_at?: ?int}  $event */
    public static function record(array $event): void
    {
        $all = self::all();

        if ($event['action'] === 'deleted') {
            unset($all[$event['id']]);
        } else {
            $all[$event['id']] = [
                'id' => $event['id'],
                'cron' => (string) ($event['cron'] ?? ''),
                'prompt' => (string) ($event['prompt'] ?? ''),
                'recurring' => (bool) ($event['recurring'] ?? true),
                'human' => $event['human'] ?? null,
                'next_fire_at' => $event['next_fire_at'] ?? null,
                'created_at' => now()->timestamp,
                'fired' => 0,
                'last_fired_at' => null,
                'stopping' => false,
            ];
        }

        self::save($all);
    }

    /** O prompt que abriu o turno é o de um cron: ele disparou. */
    public static function fired(string $summary): void
    {
        $summary = trim($summary);
        $all = self::all();
        $changed = false;

        foreach ($all as $id => $cron) {
            if (trim(mb_substr($cron['prompt'], 0, self::SUMMARY_CHARS)) !== $summary) {
                continue;
            }

            $changed = true;
            if (! $cron['recurring']) {
                unset($all[$id]);

                continue;
            }
            $all[$id]['fired']++;
            $all[$id]['last_fired_at'] = now()->timestamp;
        }

        if ($changed) {
            self::save($all);
        }
    }

    /** @return array<int, array<string, mixed>> os que ainda valem, na ordem em que foram criados */
    public static function active(): array
    {
        return array_values(array_filter(self::all(), fn (array $cron) => ! self::expired($cron)));
    }

    /** @return array<int, array<string, mixed>> os que citam a tarefa ("#12", não "#123") */
    public static function forTask(int $taskId): array
    {
        return array_values(array_filter(self::active(), fn (array $cron) => preg_match('/#'.$taskId.'(?!\d)/', $cron['prompt']) === 1));
    }

    /** Marca como "parando" (o assistente foi avisado pra apagar). null = não existe. */
    public static function stopping(string $id): ?array
    {
        $all = self::all();
        if (! isset($all[$id]) || self::expired($all[$id])) {
            return null;
        }

        $all[$id]['stopping'] = true;
        self::save($all);

        return $all[$id];
    }

    public static function clear(): void
    {
        Setting::put(self::SETTING, []);
    }

    private static function expired(array $cron): bool
    {
        if ($cron['recurring']) {
            return $cron['created_at'] < now()->subDays(self::MAX_AGE_DAYS)->timestamp;
        }

        $at = $cron['next_fire_at'] !== null ? intdiv((int) $cron['next_fire_at'], 1000) : $cron['created_at'];

        return $at < now()->subMinutes(self::ONE_SHOT_GRACE_MINUTES)->timestamp;
    }

    /** @return array<string, array<string, mixed>> */
    private static function all(): array
    {
        $all = Setting::get(self::SETTING, []);

        return is_array($all) ? $all : [];
    }

    private static function save(array $all): void
    {
        Setting::put(self::SETTING, $all);
    }
}
