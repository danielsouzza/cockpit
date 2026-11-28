<?php

namespace App\Console\Commands;

use App\Domain\Projects\Services\ProjectDiscoveryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('projects:discover')]
#[Description('Registra projetos já configurados (Docker+Traefik) e rodando, mas ainda não conhecidos pelo Cockpit.')]
class DiscoverProjects extends Command
{
    public function handle(ProjectDiscoveryService $discovery): int
    {
        $found = $discovery->discover();

        if ($found->isEmpty()) {
            $this->info('Nenhum projeto novo.');

            return self::SUCCESS;
        }

        foreach ($found as $project) {
            $this->info("Descoberto: {$project->name} ({$project->slug}) — {$project->path}");
        }

        return self::SUCCESS;
    }
}
