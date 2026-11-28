<?php

namespace App\Domain\Integrations\Contracts;

use App\Models\WorkItem;

/**
 * Plugável de propósito — a tela de arrastar-e-soltar, as tabelas
 * (integrations/project_work_boards/work_items), e o fluxo de disparo
 * do agente não sabem nada sobre ClickUp especificamente, só conversam
 * com isto. Um driver novo (Trello, Jira, Linear) é só implementar esta
 * interface.
 */
interface IntegrationDriver
{
    /**
     * Listas/quadros disponíveis pra vincular a um projeto — pra
     * escolher pelo nome na UI, sem precisar copiar id de lugar nenhum
     * (URL do ClickUp confunde fácil, view de Space agregada vs. lista
     * única não é óbvio de diferenciar).
     *
     * @return array<int, array{id: string, path: string}>
     */
    public function listAvailableLists(): array;

    /**
     * Busca as tarefas abertas de UMA lista/quadro específico — qual
     * lista é escolha do projeto (ProjectWorkBoard), não da integração
     * como um todo.
     *
     * @return array<int, array{external_id: string, title: string, description: ?string, status: ?string, assignee_ids: array<int, string>}>
     */
    public function fetchWorkItems(string $listId): array;

    /**
     * "Quem sou eu" na origem — buscado uma vez ao conectar, usado pra
     * filtrar "só minhas tarefas" e como validação do token na hora de
     * conectar (falha aqui = token errado, você sabe na hora).
     */
    public function currentUserId(): string;

    /**
     * Chamado quando você clica "Iniciar" numa tarefa — antes do
     * agente começar a trabalhar.
     */
    public function moveToInProgress(WorkItem $item): void;

    /**
     * Chamado quando você aprova o resultado no Cockpit.
     */
    public function moveToDone(WorkItem $item): void;
}
