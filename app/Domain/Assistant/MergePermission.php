<?php

namespace App\Domain\Assistant;

use App\Models\Setting;
use stdClass;

/**
 * Merge de PR pedido pelo assistente. O pedido chega no projeto repassado
 * pelo assistente, não digitado pelo usuário, e o modo auto do Claude Code
 * barra o `gh pr merge` (merge na main costuma publicar). Com a flag ligada
 * em Configurações, o Cockpit põe a regra RULE no permissions.allow do
 * .claude/settings.json de cada projeto, o que vale antes da trava;
 * desligada, tira a regra (inclusive se o usuário a pôs à mão).
 */
class MergePermission
{
    public const SETTING = 'assistant.allow_merge';

    public const RULE = 'Bash(gh pr merge:*)';

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public static function setEnabled(bool $on): void
    {
        Setting::put(self::SETTING, $on);
    }

    /** Põe ou tira a regra em $settings. true = mudou algo. */
    public static function apply(stdClass $settings, bool $on): bool
    {
        $permissions = ($settings->permissions ?? null) instanceof stdClass ? $settings->permissions : null;
        $allow = is_array($permissions?->allow ?? null) ? $permissions->allow : [];
        $has = in_array(self::RULE, $allow, true);

        if ($on === $has) {
            return false;
        }

        $permissions ??= new stdClass;
        $allow = $on ? [...$allow, self::RULE] : array_values(array_filter($allow, fn ($r) => $r !== self::RULE));

        if ($allow === []) {
            unset($permissions->allow);
        } else {
            $permissions->allow = $allow;
        }

        if (get_object_vars($permissions) === []) {
            unset($settings->permissions);
        } else {
            $settings->permissions = $permissions;
        }

        return true;
    }
}
