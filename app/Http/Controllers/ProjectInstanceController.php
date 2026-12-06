<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\MonorepoInstanceService;
use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Http\Requests\StoreInstanceRequest;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ProjectInstanceController extends Controller
{
    public function __construct(
        private readonly WorktreeInstanceService $worktrees,
        private readonly MonorepoService $monorepo,
        private readonly MonorepoInstanceService $monorepoFronts,
    ) {}

    public function store(StoreInstanceRequest $request, Project $project): RedirectResponse
    {
        try {
            $instance = $this->monorepo->isMonorepo($project)
                ? $this->monorepoFronts->create($project, (string) $request->validated('name'), $request->validated('repos', []))
                : $this->worktrees->create($project, $request->validated('name'), $request->validated('base'), $request->boolean('existing'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return redirect()->route('projects.show', $instance);
    }

    public function destroy(Request $request, Project $instance): RedirectResponse
    {
        $parentId = $instance->parent_project_id;

        try {
            $instance->is_worktree && $instance->parent && $this->monorepo->isMonorepo($instance->parent)
                ? $this->monorepoFronts->destroy($instance, $request->boolean('confirmed'))
                : $this->worktrees->destroy($instance, $request->boolean('confirmed'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['instance' => $e->getMessage()]);
        }

        return redirect()->route('projects.show', $parentId);
    }
}
