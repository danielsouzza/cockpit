<?php

namespace App\Console\Commands;

use App\Domain\Integrations\Services\SyncWorkItemsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('integrations:sync')]
#[Description('Sincroniza tarefas de todas as integrações configuradas (ClickUp, etc.) pra dentro de work_items.')]
class SyncIntegrations extends Command
{
    public function handle(SyncWorkItemsService $sync): int
    {
        $sync->syncAll();

        $this->info('Sincronização concluída.');

        return self::SUCCESS;
    }
}
