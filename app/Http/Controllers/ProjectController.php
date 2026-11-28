<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ProjectController extends Controller
{
    /**
     * Só o nome de exibição — pasta, slug ({slug}.localhost), containers
     * e git ficam como estão.
     */
    public function update(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);

        $project->update(['name' => trim($data['name'])]);

        return back();
    }

    public function destroy(Project $project, ProjectOnboardingService $onboarding): RedirectResponse
    {
        try {
            $onboarding->offboard($project);
        } catch (RuntimeException $e) {
            return back()->withErrors(['project' => $e->getMessage()]);
        }

        return redirect()->route('dashboard');
    }
}
