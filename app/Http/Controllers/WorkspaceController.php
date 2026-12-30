<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\WorktreeInstanceService;
use App\Models\ClaudeAccount;
use App\Models\WorkspacePane;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tela Workspace: vários terminais do Claude (um por pasta) numa matriz
 * que sempre preenche a tela. Só o terminal — preview, logs etc. ficam
 * na página do espaço. O front calcula o encaixe e manda o layout
 * inteiro a cada mudança (adicionar, remover, mover, redimensionar).
 */
class WorkspaceController extends Controller
{
    public function __construct(private readonly WorktreeInstanceService $worktrees) {}

    public function index(): Response
    {
        // Conta em que cada sessão está rodando (gravada no spawn), pelo nome.
        $accounts = ClaudeAccount::pluck('name', 'id');
        $panes = WorkspacePane::with(['project.latestSession', 'project.parent'])
            ->orderBy('position')
            ->get()
            ->map(fn (WorkspacePane $pane) => [
                'id' => $pane->id,
                'pinned' => $pane->pinned,
                'x' => $pane->x,
                'y' => $pane->y,
                'width' => $pane->width,
                'height' => $pane->height,
                'project' => [
                    'id' => $pane->project->id,
                    'name' => $pane->project->parent?->name ?? $pane->project->name,
                    'label' => $pane->project->is_worktree ? ($pane->project->branch ?: $pane->project->name) : 'principal',
                    // Pasta dentro do espaço: a worktree (branch) ou o repositório do monorepo; null = a principal.
                    'folder' => $pane->project->is_worktree
                        ? ($pane->project->branch ?: $pane->project->name)
                        : ($pane->project->parent ? $pane->project->name : null),
                    'path' => $pane->project->path,
                    'branch' => $this->worktrees->currentBranch($pane->project) ?? $pane->project->branch,
                ],
                'agentSession' => $pane->project->latestSession ? [
                    'id' => $pane->project->latestSession->id,
                    'status' => $pane->project->latestSession->status,
                    'activity' => $pane->project->latestSession->activity,
                    'account' => $accounts[$pane->project->latestSession->claude_account_id] ?? null,
                ] : null,
            ]);

        return Inertia::render('Workspace', [
            'panes' => $panes,
            'agentRunnerWsUrl' => config('cockpit.agent_runner_ws_url'),
            'hookToken' => config('cockpit.hook_token'),
        ]);
    }

    /**
     * Layout completo, na ordem da fila. Pasta que não veio sai do
     * workspace (a sessão do Claude continua rodando).
     */
    public function update(Request $request): RedirectResponse
    {
        $cols = WorkspacePane::COLUMNS;
        $rows = WorkspacePane::ROWS;

        $validated = $request->validate([
            'panes' => ['present', 'array', 'max:'.($cols * $rows)],
            'panes.*.project_id' => ['required', 'integer', 'distinct', Rule::exists('projects', 'id')],
            'panes.*.x' => ['required', 'integer', 'min:0', 'max:'.($cols - 1)],
            'panes.*.y' => ['required', 'integer', 'min:0', 'max:'.($rows - 1)],
            'panes.*.w' => ['required', 'integer', 'min:1', 'max:'.$cols],
            'panes.*.h' => ['required', 'integer', 'min:1', 'max:'.$rows],
            'panes.*.pinned' => ['sometimes', 'boolean'],
        ]);

        foreach ($validated['panes'] as $i => $pane) {
            if ($cols < $pane['x'] + $pane['w'] || $rows < $pane['y'] + $pane['h']) {
                throw ValidationException::withMessages(["panes.{$i}" => 'Quadro fora da grade.']);
            }
        }

        DB::transaction(function () use ($validated) {
            $projectIds = array_column($validated['panes'], 'project_id');
            WorkspacePane::whereNotIn('project_id', $projectIds)->delete();

            foreach (array_values($validated['panes']) as $position => $pane) {
                WorkspacePane::updateOrCreate(['project_id' => $pane['project_id']], [
                    'position' => $position,
                    'x' => $pane['x'],
                    'y' => $pane['y'],
                    'width' => $pane['w'],
                    'height' => $pane['h'],
                    ...(array_key_exists('pinned', $pane) ? ['pinned' => $pane['pinned']] : []),
                ]);
            }
        });

        return back();
    }
}
