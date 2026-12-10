<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Http\Requests\StoreInstanceRequest;
use App\Jobs\ProvisionProject;
use App\Models\Project;
use App\Models\ProjectProvision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ProjectInstanceController extends Controller
{
    public function __construct(private readonly WorktreeInstanceService $worktrees, private readonly MonorepoService $monorepo) {}

    public function store(StoreInstanceRequest $request, Project $project): RedirectResponse
    {
        if ($this->monorepo->isMonorepo($project)) {
            return back()->withErrors(['name' => 'Espaço monorepo não tem frente: crie a frente no projeto do repositório.']);
        }

        try {
            $base = $request->validated('base');
            $existing = $request->boolean('existing');
            $plan = $this->worktrees->plan($project, $request->validated('name'), $base, $existing);
            $provision = Cache::lock('worktree-provision:'.$plan['path'], 15)->block(5, function () use ($project, $plan, $base, $existing) {
                $pending = ProjectProvision::where('source', 'worktree')
                    ->where('path', $plan['path'])
                    ->whereIn('status', ['pending', 'running'])
                    ->first();

                if ($pending) {
                    return $pending;
                }

                $provision = ProjectProvision::create([
                    ...$plan,
                    'source' => 'worktree',
                    'options' => ['parent_id' => $project->id, 'base' => $base, 'existing' => $existing],
                ]);

                try {
                    ProvisionProject::dispatch($provision);
                } catch (\Throwable $e) {
                    $provision->update(['status' => 'failed', 'error' => 'Não foi possível enfileirar a criação da frente.']);
                    report($e);
                }

                return $provision;
            });
        } catch (RuntimeException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return redirect()->route('provisions.show', $provision);
    }

    public function destroy(Request $request, Project $instance): RedirectResponse
    {
        $parentId = $instance->parent_project_id;

        try {
            $this->worktrees->destroy($instance, $request->boolean('confirmed'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['instance' => $e->getMessage()]);
        }

        return redirect()->route('projects.show', $parentId);
    }
}
