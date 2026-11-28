<?php

namespace App\Domain\Integrations\Services;

use App\Models\ProjectWorkBoard;
use App\Models\WorkItem;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puxa as tarefas de UM board (projeto+lista) e upserta em work_items —
 * title/description/external_status sempre vêm do servidor de origem;
 * `started` nunca é tocado aqui, é estado local (clicou "Iniciar").
 */
class SyncWorkItemsService
{
    public function sync(ProjectWorkBoard $board): int
    {
        $items = $board->integration->driver()->fetchWorkItems($board->external_list_id);

        foreach ($items as $item) {
            WorkItem::updateOrCreate(
                ['project_work_board_id' => $board->id, 'external_id' => $item['external_id']],
                [
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'external_status' => $item['status'],
                    'assignee_ids' => $item['assignee_ids'] ?? [],
                    'synced_at' => now(),
                ],
            );
        }

        $board->update(['last_synced_at' => now()]);

        return count($items);
    }

    /**
     * Um board quebrado (lista apagada, token vencido) não pode travar
     * os outros — cada um tenta o seu, erro vira log, não exception
     * propagada.
     */
    public function syncAll(): void
    {
        foreach (ProjectWorkBoard::all() as $board) {
            try {
                $this->sync($board);
            } catch (Throwable $e) {
                Log::warning('Falha sincronizando board.', [
                    'board_id' => $board->id,
                    'project_id' => $board->project_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
