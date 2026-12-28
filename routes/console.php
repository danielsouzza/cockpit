<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fase 4's integrações de quadro de tarefas — see
// app/Domain/Integrations/Services/SyncWorkItemsService.php. No-op
// while zero integrations are configured.
Schedule::command('integrations:sync')->everyFiveMinutes();
// Sessão parada por limite volta quando a conta libera (AccountFailover).
Schedule::command('cockpit:resume-limited')->everyMinute()->withoutOverlapping();
// Container de projeto volta sozinho quando o Docker reinicia (KeepProjectsUp).
Schedule::command('cockpit:keep-projects-up')->everyMinute()->withoutOverlapping();
