<?php

namespace App\Http\Controllers;

use App\Domain\Services\ServiceCatalog;
use App\Domain\Services\ServiceDatabases;
use App\Domain\Services\ServiceManager;
use App\Models\Service;
use App\Models\ServiceDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class ServiceController extends Controller
{
    public function __construct(
        private readonly ServiceManager $manager,
        private readonly ServiceDatabases $databases,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Services/Index', [
            'services' => fn () => $this->present(),
            'catalog' => ServiceCatalog::forUi(),
            'categories' => ServiceCatalog::CATEGORIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $types = array_column(ServiceCatalog::forUi(), 'type');
        $data = $request->validate([
            'type' => ['required', Rule::in($types)],
            'name' => ['required', 'string', 'regex:'.ServiceManager::NAME],
            'version' => ['nullable', 'string', 'max:40'],
            'host_port' => ['nullable', 'integer', 'between:1024,65535'],
        ]);

        if (! empty($data['version']) && ! in_array($data['version'], ServiceCatalog::get($data['type'])['versions'], true)) {
            return back()->withErrors(['version' => 'Versão não disponível.']);
        }

        try {
            $this->manager->create($data['type'], $data['name'], $data['version'] ?? null, $data['host_port'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['service' => $e->getMessage()]);
        }

        return back();
    }

    public function action(Service $service, string $action): RedirectResponse
    {
        try {
            match ($action) {
                'start' => $this->manager->start($service),
                'stop' => $this->manager->stop($service),
                'restart' => $this->manager->restart($service),
            };
        } catch (RuntimeException $e) {
            return back()->withErrors(['service' => $e->getMessage()]);
        }

        return back();
    }

    public function destroy(Request $request, Service $service): RedirectResponse
    {
        try {
            $this->manager->remove($service, $request->boolean('delete_data'));
        } catch (RuntimeException $e) {
            return back()->withErrors(['service' => $e->getMessage()]);
        }

        return back();
    }

    public function logs(Service $service): JsonResponse
    {
        return response()->json(['log' => $this->manager->logs($service)]);
    }

    public function storeDatabase(Request $request, Service $service): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-zA-Z0-9_]+$/'],
            'username' => ['nullable', 'string', 'max:63', 'regex:/^[a-zA-Z0-9_]+$/'],
            'password' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $this->databases->create($service, $data['name'], $data['username'] ?? null, $data['password'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['database' => $e->getMessage()]);
        }

        return back();
    }

    public function destroyDatabase(ServiceDatabase $database): RedirectResponse
    {
        try {
            $this->databases->drop($database);
        } catch (RuntimeException $e) {
            return back()->withErrors(['database' => $e->getMessage()]);
        }

        return back();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function present(): array
    {
        $states = $this->manager->states();

        return Service::with(['databases', 'projects:id,name,slug'])->orderBy('name')->get()->map(function (Service $s) use ($states) {
            $definition = $s->definition();

            return [
                'id' => $s->id,
                'type' => $s->type,
                'label' => $definition['label'],
                'category' => $definition['category'],
                'name' => $s->name,
                'version' => $s->version,
                'container' => $s->container,
                'managed' => $s->managed,
                'state' => $states[$s->container]['state'] ?? 'missing',
                'status' => $states[$s->container]['status'] ?? 'Container não existe',
                'host' => $s->container,
                'port' => $definition['port'] ?? null,
                'host_port' => $s->host_port,
                'url' => $this->manager->url($s),
                'credentials' => $s->credentials ?? [],
                'is_database' => isset($definition['engine']),
                'databases' => $s->databases->map(fn ($d) => [
                    'id' => $d->id,
                    'name' => $d->name,
                    'username' => $d->username,
                    'password' => $d->password,
                    'projects' => $s->projects->where('pivot.service_database_id', $d->id)->pluck('name')->values(),
                ])->values(),
                'projects' => $s->projects->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
            ];
        })->all();
    }
}
