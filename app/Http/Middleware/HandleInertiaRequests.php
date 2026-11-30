<?php

namespace App\Http\Middleware;

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\VoiceSettings;
use App\Domain\Projects\Presenters\SpaceTree;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Sidebar "Espaços" (árvore + status de cada agente). Closure:
            // só roda quando a página é renderizada, e `only: [...]` em
            // reloads parciais pula.
            'spaces' => fn () => app(SpaceTree::class)->all(),
            'assistant' => fn () => ['name' => AssistantWorkspace::name(), 'voice' => app(VoiceSettings::class)->current()],
        ];
    }
}
