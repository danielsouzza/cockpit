<?php

namespace App\Domain\Projects\Presenters;

use App\Domain\Agents\Services\SessionLiveness;
use App\Models\Project;
use Illuminate\Support\Collection;

/**
 * "Espaço" na UI = projeto raiz (o repositório). Dentro dele: o checkout
 * principal + as instâncias (worktrees), cada uma uma frente de trabalho.
 * Mesmo formato pro Dashboard e pra sidebar (prop compartilhada
 * `spaces`), pra que o evento `agent-session.updated` atualize os dois
 * com a mesma função no front.
 */
class SpaceTree
{
    public function __construct(private SessionLiveness $liveness) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function all(): Collection
    {
        // Antes de ler os status: derruba pra ocioso o que não tem mais
        // processo vivo no agent-runner.
        $this->liveness->reconcile();

        return Project::query()
            ->whereNull('parent_project_id')
            ->with(['latestSession', 'instances.latestSession'])
            ->orderBy('name')
            ->get()
            ->map(fn (Project $project) => $this->present($project));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Project $project): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'slug' => $project->slug,
            'branch' => $project->branch,
            'is_worktree' => $project->is_worktree,
            'status' => $project->latestSession?->status ?? 'idle',
            'summary' => $project->latestSession?->summary,
            'updated_at' => $project->latestSession?->updated_at,
            'instances' => $project->relationLoaded('instances')
                ? $project->instances->sortBy('name')->values()->map(fn (Project $instance) => $this->present($instance))
                : [],
        ];
    }
}
