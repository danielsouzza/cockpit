<?php

namespace App\Http\Controllers;

use App\Domain\Integrations\Services\SyncWorkItemsService;
use App\Models\Integration;
use App\Models\Project;
use App\Models\ProjectWorkBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * "Esse projeto puxa tarefas dessa lista do ClickUp" — o link entre um
 * projeto e uma lista de uma integração já conectada.
 */
class ProjectWorkBoardController extends Controller
{
    public function __construct(private readonly SyncWorkItemsService $sync) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        $data = $request->validate([
            'integration_id' => ['required', Rule::exists('integrations', 'id')->whereIn('driver', Integration::BOARD_DRIVERS)],
            'external_list_id' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $board = ProjectWorkBoard::create([
            'project_id' => $project->id,
            'integration_id' => $data['integration_id'],
            'external_list_id' => $data['external_list_id'],
            'name' => $data['name'] ?? null,
        ]);

        try {
            $this->sync->sync($board);
        } catch (\Throwable $e) {
            // Não deixa o board órfão com uma list_id que nem existe —
            // erro claro (ver ClickUpDriver::fetchWorkItems) sobe pro
            // formulário, você corrige e tenta de novo.
            $board->delete();

            return back()->withErrors(['external_list_id' => $e->getMessage()]);
        }

        return back();
    }

    public function destroy(ProjectWorkBoard $workBoard): RedirectResponse
    {
        $workBoard->delete();

        return back();
    }

    public function sync(ProjectWorkBoard $workBoard): RedirectResponse
    {
        try {
            $this->sync->sync($workBoard);
        } catch (\Throwable $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }

        return back();
    }
}
