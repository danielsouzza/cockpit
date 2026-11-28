<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\ClaudeLogin;
use App\Models\DiscoveredProject;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    /** Espaços vêm da prop compartilhada `spaces` (HandleInertiaRequests). */
    public function index(ClaudeLogin $claude): Response
    {
        $candidates = DiscoveredProject::query()
            ->whereNull('dismissed_at')
            ->orderBy('name')
            ->get(['id', 'slug', 'name', 'path']);

        return Inertia::render('Dashboard', [
            'candidates' => $candidates,
            // Só monta o terminal de login quando sabe que falta login.
            'claudeLogin' => $claude->loggedIn() === false ? [
                'wsUrl' => config('cockpit.agent_runner_ws_url').'/ws/sessions/login?token='.config('cockpit.hook_token'),
            ] : null,
        ]);
    }
}
