<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Http\Requests\StoreInstanceRequest;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ProjectInstanceController extends Controller
{
    public function __construct(private readonly WorktreeInstanceService $worktrees) {}

    public function store(StoreInstanceRequest $request, Project $project): RedirectResponse
    {
        try {
            $instance = $this->worktrees->create($project, $request->validated('name'), $request->validated('base'), $request->boolean('existing'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        return redirect()->route('projects.show', $instance);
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
