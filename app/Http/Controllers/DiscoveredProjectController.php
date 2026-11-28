<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Models\DiscoveredProject;
use Illuminate\Http\RedirectResponse;

class DiscoveredProjectController extends Controller
{
    public function confirm(DiscoveredProject $discoveredProject, ProjectOnboardingService $onboarding): RedirectResponse
    {
        $project = $onboarding->onboard($discoveredProject);

        return redirect()->route('projects.show', $project);
    }

    public function dismiss(DiscoveredProject $discoveredProject): RedirectResponse
    {
        $discoveredProject->update(['dismissed_at' => now()]);

        return back();
    }
}
