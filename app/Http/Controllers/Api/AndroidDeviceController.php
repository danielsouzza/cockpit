<?php

namespace App\Http\Controllers\Api;

use App\Domain\Projects\Android\AndroidDevice;
use App\Domain\Projects\Android\AndroidDeviceProfile;
use App\Domain\Projects\Provisioning\AndroidStack;
use App\Domain\Projects\Setup\SetupTools;
use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Ferramentas android_* e configurar_android do MCP `cockpit`: o Claude
 * de um projeto Android usa o app no emulador (ver AndroidDevice).
 * Projeto pela pasta (`path`), erro de domínio volta 422 com a mensagem —
 * igual ao ProjectSetupController.
 */
class AndroidDeviceController extends Controller
{
    public function __construct(private SetupTools $tools, private AndroidDevice $device) {}

    public function configure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'module' => ['nullable', 'string', 'max:100', 'regex:/^[\w-]+$/'],
            'jdk' => ['nullable', 'integer', Rule::in(array_values(config('cockpit.android.jdk')))],
            ...AndroidDeviceProfile::rules(required: false),
        ]);
        set_time_limit(3600);

        return $this->respond($request, fn (Project $p) => ['output' => $this->tools->configureAndroid(
            $p,
            array_intersect_key($data, array_flip(['module', 'jdk'])),
            AndroidDeviceProfile::fromInput($data, AndroidStack::detect($p->path)),
        )], android: false);
    }

    public function run(Request $request): JsonResponse
    {
        set_time_limit((int) config('cockpit.android.build_timeout') + 400);

        return $this->respond($request, fn (Project $p) => $this->device->run($p));
    }

    public function build(Request $request): JsonResponse
    {
        set_time_limit((int) config('cockpit.android.build_timeout') + 60);

        return $this->respond($request, fn (Project $p) => $this->device->build($p));
    }

    public function launch(Request $request): JsonResponse
    {
        return $this->respond($request, function (Project $p) use ($request) {
            if ($request->boolean('restart')) {
                $this->device->forceStop($p);
            }

            return $this->device->launch($p);
        });
    }

    public function snapshot(Request $request): JsonResponse
    {
        return $this->respond($request, fn (Project $p) => ['snapshot' => $this->device->snapshot($p, $request->input('filter'))]);
    }

    public function tap(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['nullable', 'integer', 'min:1'],
            'x' => ['nullable', 'integer', 'min:0', 'required_without:ref'],
            'y' => ['nullable', 'integer', 'min:0', 'required_without:ref'],
        ]);

        return $this->respond($request, fn (Project $p) => $this->device->tap($p, $data['ref'] ?? null, $data['x'] ?? null, $data['y'] ?? null));
    }

    public function type(Request $request): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000']]);

        return $this->respond($request, fn (Project $p) => $this->device->type($p, $data['text']));
    }

    public function key(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', Rule::in(array_keys(AndroidDevice::KEYS))]]);

        return $this->respond($request, fn (Project $p) => $this->device->key($p, $data['key']));
    }

    public function swipe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'x1' => ['required', 'integer', 'min:0'], 'y1' => ['required', 'integer', 'min:0'],
            'x2' => ['required', 'integer', 'min:0'], 'y2' => ['required', 'integer', 'min:0'],
            'ms' => ['nullable', 'integer', 'between:50,5000'],
        ]);

        return $this->respond($request, fn (Project $p) => $this->device->swipe($p, $data['x1'], $data['y1'], $data['x2'], $data['y2'], $data['ms'] ?? 300));
    }

    public function screenshot(Request $request): JsonResponse
    {
        return $this->respond($request, fn (Project $p) => ['png' => $this->device->screenshot($p)]);
    }

    public function logcat(Request $request): JsonResponse
    {
        return $this->respond($request, fn (Project $p) => ['logcat' => $this->device->logcat($p, max(10, min((int) $request->input('lines', 200), 2000)))]);
    }

    private function respond(Request $request, callable $action, bool $android = true): JsonResponse
    {
        try {
            $project = $this->tools->resolve((string) $request->input('path'));

            if ($android && ! $project->isAndroid()) {
                throw new RuntimeException("{$project->name} não está configurado como Android — use configurar_android.");
            }

            return response()->json($action($project));
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
