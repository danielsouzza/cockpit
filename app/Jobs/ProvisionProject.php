<?php

namespace App\Jobs;

use App\Domain\Projects\Provisioning\ProjectProvisioner;
use App\Domain\Projects\Provisioning\ProvisionRun;
use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Models\Project;
use App\Models\ProjectProvision;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Minutos de build/composer/npm — fora do request. tries=1: o
 * provisioner já desfaz o que fez quando falha; tentar de novo sozinho
 * só repetiria o mesmo erro (e o retry_after de 90s do driver database
 * re-entregaria um job longo ainda rodando — por isso o timeout vem
 * daqui, e failOnTimeout pra não reentrar).
 */
class ProvisionProject implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public ProjectProvision $provision)
    {
        $this->onConnection('provisioning')->onQueue('provisioning');
    }

    public function handle(ProjectProvisioner $provisioner, WorktreeInstanceService $worktrees): void
    {
        if ($this->provision->source === 'worktree') {
            $claimed = ProjectProvision::whereKey($this->provision->id)
                ->where('status', 'pending')
                ->update(['status' => 'running']);

            if ($claimed === 0) {
                return;
            }

            $progress = new ProvisionRun($this->provision);

            try {
                $front = $worktrees->create(
                    Project::findOrFail($this->provision->option('parent_id')),
                    $this->provision->name,
                    $this->provision->option('base'),
                    $this->provision->option('existing'),
                    $progress,
                );
                $this->provision->update(['status' => 'succeeded', 'project_id' => $front->id]);
            } finally {
                $progress->flush();
            }

            return;
        }

        $provisioner->provision($this->provision);
    }

    public function failed(?\Throwable $e): void
    {
        $this->provision->refresh();

        if ($this->provision->isActive()) {
            $this->provision->update(['status' => 'failed', 'error' => $e?->getMessage() ?? 'Job falhou.']);
        }
    }
}
