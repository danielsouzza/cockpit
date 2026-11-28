<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use App\Models\WorkItem;
use Illuminate\Http\RedirectResponse;

/**
 * Fase 4: clicar "Iniciar" numa tarefa sincronizada — dispara o agente
 * com o prompt já montado a partir da tarefa, sem digitar nada
 * manualmente. O projeto já é conhecido (via o board da tarefa), não
 * precisa escolher — diferente do drag-across-projects original do
 * mockup, aqui cada board já pertence a um projeto só.
 */
class WorkItemController extends Controller
{
    public function __construct(private readonly DispatchSessionService $dispatcher) {}

    public function start(WorkItem $workItem): RedirectResponse
    {
        $workItem->load('board.project');
        $project = $workItem->board->project;

        $agentSession = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        $prompt = $workItem->description
            ? "{$workItem->title}\n\n{$workItem->description}"
            : $workItem->title;

        $this->dispatcher->spawnWithPrompt($agentSession, $prompt);

        $workItem->update(['started' => true]);

        try {
            $workItem->board->integration->driver()->moveToInProgress($workItem);
        } catch (\Throwable) {
            // não trava o fluxo local por causa de uma falha na origem —
            // a tarefa já foi marcada e o agente já começou a trabalhar
        }

        return redirect()->route('projects.show', $project);
    }
}
