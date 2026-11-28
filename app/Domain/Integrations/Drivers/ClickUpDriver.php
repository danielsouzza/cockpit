<?php

namespace App\Domain\Integrations\Drivers;

use App\Domain\Integrations\Contracts\IntegrationDriver;
use App\Models\Integration;
use App\Models\WorkItem;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * ClickUp API v2. Auth is the personal token used AS-IS in the
 * Authorization header — no "Bearer " prefix, that's how ClickUp's own
 * personal tokens (pk_...) work, unlike most APIs.
 *
 * moveToInProgress/moveToDone use ClickUp's own default status names
 * ("in progress"/"complete") — lists have CUSTOM status names per
 * workspace, these are only guaranteed to exist on a fresh unmodified
 * list. Known limitation for now: se sua lista usa nomes diferentes,
 * essas duas chamadas vão falhar (logadas, não travam o fluxo local) —
 * configurável por projeto é a próxima melhoria óbvia se isso morder.
 */
class ClickUpDriver implements IntegrationDriver
{
    private const BASE_URL = 'https://api.clickup.com/api/v2';

    public function __construct(private readonly Integration $integration) {}

    /**
     * Percorre times → espaços → pastas/listas soltas — mesma hierarquia
     * que aparece na barra lateral do ClickUp. `path` monta o "onde"
     * ("Time / Produto", "Time / Sprints / Sprint 1") pra ficar
     * claro qual é qual sem precisar adivinhar pela URL.
     */
    public function listAvailableLists(): array
    {
        $teams = $this->request()->get(self::BASE_URL.'/team')->throw()->json('teams', []);

        $lists = [];

        foreach ($teams as $team) {
            $spaces = $this->request()
                ->get(self::BASE_URL."/team/{$team['id']}/space", ['archived' => 'false'])
                ->throw()->json('spaces', []);

            foreach ($spaces as $space) {
                $folders = $this->request()
                    ->get(self::BASE_URL."/space/{$space['id']}/folder", ['archived' => 'false'])
                    ->throw()->json('folders', []);

                foreach ($folders as $folder) {
                    foreach ($folder['lists'] ?? [] as $list) {
                        $lists[] = ['id' => $list['id'], 'path' => "{$space['name']} / {$folder['name']} / {$list['name']}"];
                    }
                }

                $folderlessLists = $this->request()
                    ->get(self::BASE_URL."/space/{$space['id']}/list", ['archived' => 'false'])
                    ->throw()->json('lists', []);

                foreach ($folderlessLists as $list) {
                    $lists[] = ['id' => $list['id'], 'path' => "{$space['name']} / {$list['name']}"];
                }
            }
        }

        return $lists;
    }

    public function fetchWorkItems(string $listId): array
    {
        $response = $this->request()->get(self::BASE_URL."/list/{$listId}/task", ['archived' => 'false']);

        if (! $response->successful()) {
            throw new RuntimeException(
                "ClickUp recusou a lista {$listId}: HTTP {$response->status()} — {$response->body()}"
            );
        }

        return collect($response->json('tasks', []))
            ->map(fn (array $task) => [
                'external_id' => $task['id'],
                'title' => $task['name'],
                'description' => $task['description'] ?? null,
                'status' => $task['status']['status'] ?? null,
                'assignee_ids' => collect($task['assignees'] ?? [])->pluck('id')->map(fn ($id) => (string) $id)->all(),
            ])
            ->all();
    }

    public function currentUserId(): string
    {
        $response = $this->request()->get(self::BASE_URL.'/user')->throw();

        return (string) $response->json('user.id');
    }

    public function moveToInProgress(WorkItem $item): void
    {
        $this->updateStatus($item, 'in progress');
    }

    public function moveToDone(WorkItem $item): void
    {
        $this->updateStatus($item, 'complete');
    }

    private function updateStatus(WorkItem $item, string $status): void
    {
        $this->request()
            ->put(self::BASE_URL."/task/{$item->external_id}", ['status' => $status])
            ->throw();
    }

    private function request()
    {
        return Http::withHeaders(['Authorization' => $this->integration->credentials]);
    }
}
