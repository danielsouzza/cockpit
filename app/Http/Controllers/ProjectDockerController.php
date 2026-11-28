<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Provisioning\ComposeStack;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

class ProjectDockerController extends Controller
{
    public function __construct(private readonly ProjectDockerService $docker) {}

    public function start(Project $project): RedirectResponse
    {
        try {
            $this->docker->start($project);
        } catch (RuntimeException $e) {
            return back()->withErrors(['docker' => $e->getMessage()]);
        }

        return back();
    }

    public function stop(Project $project): RedirectResponse
    {
        try {
            $this->docker->stop($project);
        } catch (RuntimeException $e) {
            return back()->withErrors(['docker' => $e->getMessage()]);
        }

        return back();
    }

    public function recreate(Project $project): JsonResponse
    {
        try {
            $this->docker->recreate($project);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function containers(Project $project): JsonResponse
    {
        return response()->json(['containers' => $this->docker->containers($project)]);
    }

    public function logs(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'service' => ['required', 'string', 'max:100', 'regex:'.ComposeStack::SERVICE_NAME],
            'tail' => ['nullable', 'integer', 'between:10,5000'],
        ]);

        try {
            $log = $this->docker->logs($project, $data['service'], (int) ($data['tail'] ?? 300));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['log' => $log]);
    }
}
