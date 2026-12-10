<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Provisioning\ComposeStack;
use App\Domain\Projects\Services\ProjectDockerService;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class ProjectDockerController extends Controller
{
    public function __construct(private readonly ProjectDockerService $docker) {}

    public function start(Request $request, Project $project): JsonResponse|RedirectResponse
    {
        return $this->changeState($request, $project, true);
    }

    public function stop(Request $request, Project $project): JsonResponse|RedirectResponse
    {
        return $this->changeState($request, $project, false);
    }

    public function status(Request $request, Project $project): JsonResponse
    {
        try {
            $running = $this->docker->isRunning($project, strict: true);

            return response()->json([
                'running' => $running,
                'preview_ready' => $request->boolean('preview') && $running ? $this->docker->previewReady($project) : null,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    private function changeState(Request $request, Project $project, bool $start): JsonResponse|RedirectResponse
    {
        try {
            $state = Cache::lock("project-docker.{$project->id}", 600)->get(function () use ($project, $start) {
                if ($start) {
                    $this->docker->start($project);
                } else {
                    $this->docker->stop($project);
                }

                return ['running' => $this->docker->isRunning($project, strict: true)];
            });

            if ($state === false) {
                throw new RuntimeException('Já existe uma operação de Docker em andamento neste projeto.');
            }

            if ($state['running'] !== $start) {
                $message = $start
                    ? 'O serviço principal não ficou em execução. Confira a aba Logs.'
                    : 'O serviço principal ainda está em execução. Confira a aba Logs.';

                return $request->expectsJson()
                    ? response()->json([...$state, 'message' => $message], 422)
                    : back()->withErrors(['docker' => $message]);
            }
        } catch (RuntimeException $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->withErrors(['docker' => $e->getMessage()]);
        }

        return $request->expectsJson() ? response()->json($state) : back();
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
