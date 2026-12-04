<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Android\AndroidDevice;
use App\Domain\Projects\Android\AndroidDeviceProfile;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Setup\SetupTools;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Barra do preview de um projeto Android (AndroidPreview.jsx): os mesmos
 * comandos que o Claude usa pelas ferramentas android_*.
 */
class ProjectAndroidController extends Controller
{
    public const ACTIONS = ['back', 'home', 'apps', 'rotate', 'run', 'restart', 'status'];

    public function __construct(private readonly AndroidDevice $device, private readonly SetupTools $tools) {}

    /**
     * Cria (ou refaz) o emulador deste projeto com a tela pedida: grava,
     * refaz o override e sobe/recria o container.
     */
    public function device(Request $request, Project $project): JsonResponse
    {
        abort_unless($project->isAndroid(), 404);

        // JSON mesmo fora de api/* (lá validação vira redirect): quem chama é fetch.
        $validator = Validator::make($request->all(), AndroidDeviceProfile::rules());
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        // 1ª vez de uma API baixa a system image (~1 GB).
        set_time_limit(1500);

        try {
            $device = AndroidDeviceProfile::fromInput($data, AndroidStack::detect($project->path));
            $this->tools->configureAndroid($project, device: $device);
            $up = $this->tools->up($project);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $up['ok']
            ? response()->json(['device' => $device])
            : response()->json(['message' => "Tela salva, mas o emulador não subiu:\n".$up['output']], 422);
    }

    public function __invoke(Project $project, string $action): JsonResponse
    {
        abort_unless($project->isAndroid(), 404);

        if ($action === 'run') {
            set_time_limit((int) config('cockpit.android.build_timeout') + 400);
        }

        try {
            $result = match ($action) {
                'back', 'home', 'apps' => $this->device->key($project, $action),
                'rotate' => $this->device->rotate($project),
                'run' => $this->device->run($project),
                'restart' => $this->restart($project),
                'status' => $this->status($project),
            };
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json($result, ($result['ok'] ?? true) ? 200 : 422);
    }

    /** running=false: o emulador caiu (o resto do projeto pode estar de pé). */
    private function status(Project $project): array
    {
        if (AndroidDeviceProfile::for($project) === null) {
            return ['ok' => true, 'created' => false, 'running' => false, 'booted' => false, 'screen' => null];
        }

        $running = $this->device->emulatorRunning($project);
        $booted = $running && $this->device->booted($project);

        return ['ok' => true, 'created' => true, 'running' => $running, 'booted' => $booted, 'screen' => $booted ? $this->device->screenSize($project) : null];
    }

    private function restart(Project $project): array
    {
        $this->device->forceStop($project);

        return $this->device->launch($project);
    }
}
