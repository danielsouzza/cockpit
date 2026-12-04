<?php

namespace App\Http\Controllers\Api;

use App\Domain\Projects\Provisioning\ComposeStack;
use App\Domain\Projects\Setup\SetupTools;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * API do MCP `cockpit` (agent-runner/src/mcp/cockpit.mjs). Projeto
 * identificado pela pasta (`path` = cwd do `claude`). Erro de domínio
 * volta 422 com a mensagem — o Claude lê e decide o próximo passo.
 */
class ProjectSetupController extends Controller
{
    public function __construct(private SetupTools $tools) {}

    public function status(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($project) => $this->tools->status($project));
    }

    /** Leve: o MCP pergunta na inicialização pra escolher preview_* ou android_*. */
    public function stack(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($project) => ['stack' => $project->stack]);
    }

    public function node(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['node', 'static'])],
            'node' => ['nullable', 'integer', 'between:14,30'],
            'install' => ['nullable', 'string', 'max:300'],
            'command' => ['required_if:kind,node', 'nullable', 'string', 'max:500'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'env' => ['nullable', 'array'],
            'env.*' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->respond($request, fn ($project) => ['output' => $this->tools->configureNode($project, [
            'kind' => $data['kind'],
            'node' => $data['node'] ?? null,
            'install' => (string) ($data['install'] ?? ''),
            'command' => (string) ($data['command'] ?? ''),
            'port' => (int) $data['port'],
            'env' => array_map('strval', $data['env'] ?? []),
        ])]);
    }

    public function compose(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'string', 'max:120', 'regex:/^[\w.-]+\.ya?ml$/'],
            'web' => ['required', 'string', 'max:63', 'regex:'.ComposeStack::SERVICE_NAME],
            'port' => ['required', 'integer', 'between:1,65535'],
            'env' => ['nullable', 'array'],
            'connect' => ['nullable', 'array'],
            'connect.*' => ['string', 'max:63', 'regex:'.ComposeStack::SERVICE_NAME],
        ]);

        $env = [];
        foreach ($data['env'] ?? [] as $service => $vars) {
            if (preg_match(ComposeStack::SERVICE_NAME, (string) $service) && is_array($vars)) {
                $env[$service] = array_map('strval', $vars);
            }
        }

        return $this->respond($request, fn ($project) => ['output' => $this->tools->configureCompose($project, $data['file'], $data['web'], (int) $data['port'], $env, $data['connect'] ?? [])]);
    }

    public function env(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'string', 'max:120'],
            'vars' => ['required', 'array', 'min:1'],
            'vars.*' => ['nullable', 'string', 'max:4000'],
        ]);

        return $this->respond($request, fn ($project) => ['output' => $this->tools->setEnv($project, $data['file'], array_map('strval', $data['vars']))]);
    }

    public function database(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service' => ['nullable', 'string', 'max:31'],
            'engine' => ['nullable', Rule::in(['mysql', 'pgsql'])],
            'name' => ['nullable', 'string', 'max:63', 'regex:/^[a-zA-Z0-9_-]+$/'],
        ]);

        return $this->respond($request, fn ($project) => $this->tools->database($project, $data['service'] ?? null, $data['engine'] ?? null, $data['name'] ?? null));
    }

    public function connect(Request $request): JsonResponse
    {
        $data = $request->validate(['service' => ['required', 'string', 'max:31']]);

        return $this->respond($request, fn ($project) => $this->tools->connectService($project, $data['service']));
    }

    public function install(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:31'],
        ]);

        return $this->respond($request, fn () => $this->tools->installService($data['type'], $data['name'] ?? null));
    }

    public function up(Request $request): JsonResponse
    {
        set_time_limit(1900);

        return $this->respond($request, fn ($project) => $this->tools->up($project));
    }

    public function stop(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($project) => $this->tools->stop($project));
    }

    public function recreate(Request $request): JsonResponse
    {
        set_time_limit(1900);

        return $this->respond($request, fn ($project) => $this->tools->recreate($project));
    }

    public function logs(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($project) => ['logs' => $this->tools->logs($project, $request->input('service') ?: null, (int) $request->input('tail', 150))]);
    }

    public function exec(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service' => ['nullable', 'string', 'max:63', 'regex:'.ComposeStack::SERVICE_NAME],
            'command' => ['required', 'string', 'max:2000'],
        ]);
        set_time_limit(1000);

        return $this->respond($request, fn ($project) => $this->tools->exec($project, $data['service'] ?? null, $data['command']));
    }

    public function check(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($project) => $this->tools->check($project, (string) $request->input('uri', '/')));
    }

    private function respond(Request $request, callable $action): JsonResponse
    {
        try {
            $project = $this->tools->resolve((string) $request->input('path'));

            return response()->json($action($project));
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
