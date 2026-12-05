<?php

namespace App\Domain\Assistant;

use App\Models\Setting;

/**
 * Avisos dos projetos que o assistente não pediu (esperando decisão,
 * limite de conta): com a chave desligada (sino do dock), não vão pra ele.
 * Resultado de tarefa que ele mandou chega sempre.
 */
class ProjectNotices
{
    public const SETTING = 'assistant.project_notices';

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, true);
    }

    public static function setEnabled(bool $on): void
    {
        Setting::put(self::SETTING, $on);
    }
}
