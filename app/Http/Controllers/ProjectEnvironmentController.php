<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Provisioning\LocalFiles;
use App\Domain\Projects\Services\ProjectEnvironment;
use App\Domain\Services\ServiceDatabases;
use App\Domain\Services\ServiceManager;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Aba Environment do espaço: edita os .env do projeto e liga serviços
 * (as variáveis de conexão entram no arquivo escolhido).
 */
class ProjectEnvironmentController extends Controller
{
    public function __construct(
        private readonly ProjectEnvironment $env,
        private readonly ServiceManager $services,
        private readonly ServiceDatabases $databases,
    ) {}

    public function show(Request $request, Project $project): JsonResponse
    {
        $files = $this->env->files($project);
        $file = $request->query('file', $files[0] ?? '.env');

        try {
            $content = $this->env->read($project, $file);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $project->load('services.databases');

        return response()->json([
            'files' => $files ?: ['.env'],
            'file' => $file,
            'content' => $content,
            'linked' => $project->services->map(fn (Service $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'label' => $s->definition()['label'],
                'database' => $s->databases->firstWhere('id', $s->pivot->service_database_id)?->name,
            ])->values(),
            'available' => Service::with('databases:id,service_id,name')->orderBy('name')->get()->map(fn (Service $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'label' => $s->definition()['label'],
                'category' => $s->category(),
                'databases' => $s->databases->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
            ])->filter(fn ($s) => in_array($s['category'], ['database', 'cache', 'mail'], true))->values(),
        ]);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'string', 'max:200'],
            'content' => ['present', 'nullable', 'string', 'max:200000'],
        ]);

        try {
            $this->env->write($project, $data['file'], (string) $data['content']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Liga um serviço ao projeto e grava as variáveis de conexão no .env
     * escolhido. Banco: um existente ou um novo com o slug do projeto.
     */
    public function connect(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'service_id' => ['required', 'exists:services,id'],
            'file' => ['required', 'string', 'max:200'],
            'database' => ['nullable', 'string', 'max:63'], // id | "new"
        ]);

        $service = Service::findOrFail($data['service_id']);
        $database = null;

        try {
            if ($service->category() === 'database') {
                $database = ($data['database'] ?? 'new') === 'new'
                    ? $this->databases->create($service, $project->slug)[0]
                    : ServiceDatabase::where('service_id', $service->id)->findOrFail((int) $data['database']);
            }

            $path = $this->env->resolve($project, $data['file']);
            $content = (string) @file_get_contents($path);
            foreach ($this->services->connectionEnv($service, $database) as $key => $value) {
                $content = LocalFiles::setEnv($content, $key, $value);
            }
            file_put_contents($path, ltrim(rtrim($content, "\n")."\n", "\n"));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->services->link($project, $service, $database);

        return response()->json(['ok' => true]);
    }

    public function disconnect(Project $project, Service $service): JsonResponse
    {
        $project->services()->detach($service->id);

        return response()->json(['ok' => true]);
    }
}
