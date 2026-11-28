<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\PreviewRouteService;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use RuntimeException;

class ProjectPreviewController extends Controller
{
    public function __construct(private readonly PreviewRouteService $previewRoutes) {}

    /**
     * Chamado ao abrir uma sessão de preview extra — garante que o
     * Traefik roteia `*.slug.localhost`. Idempotente.
     */
    public function store(Project $project): RedirectResponse
    {
        try {
            $this->previewRoutes->ensure($project);
        } catch (RuntimeException $e) {
            return back()->withErrors(['preview' => $e->getMessage()]);
        }

        return back();
    }
}
