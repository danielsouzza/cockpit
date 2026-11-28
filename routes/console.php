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
