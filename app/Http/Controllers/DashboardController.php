<?php

namespace App\Http\Controllers;

use App\Models\DiscoveredProject;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /** Espaços vêm da prop compartilhada `spaces` (HandleInertiaRequests). */
    public function index(): Response
    {
        $candidates = DiscoveredProject::query()
            ->whereNull('dismissed_at')
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'path']);

        return Inertia::render('Dashboard', [
            'candidates' => $candidates,
        ]);
    }
}
