<?php

namespace App\Domain\Agents;

use App\Models\Setting;

class ContextCompaction
{
    public const SETTING = 'assistant.auto_compaction';

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, true);
    }

    public static function setEnabled(bool $enabled): void
    {
        Setting::put(self::SETTING, $enabled);
    }

    public static function forSession(bool $assistant): array
    {
        $context = config('cockpit.context.'.($assistant ? 'assistant' : 'project'));

        return ['enabled' => self::enabled(), ...$context];
    }
}
