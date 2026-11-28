<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Fase 1's "descoberta automática de projetos" — see
// app/Domain/Projects/Services/ProjectDiscoveryService.php. Needs
// `php artisan schedule:work` actually running (supervisord, see
// docker/supervisord.conf) — the schedule itself does nothing on its
// own, this just registers what's due.
Schedule::command('projects:discover')->everyMinute();

// Fase 4's integrações de quadro de tarefas — see
// app/Domain/Integrations/Services/SyncWorkItemsService.php. No-op
// while zero integrations are configured.
Schedule::command('integrations:sync')->everyFiveMinutes();
