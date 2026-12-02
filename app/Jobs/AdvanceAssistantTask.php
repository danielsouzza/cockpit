<?php

namespace App\Jobs;

use App\Domain\Assistant\AssistantTasks;
use App\Models\Project;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fim de turno de um projeto com tarefa de plano do assistente esperando:
 * reabre o terminal (plano aprovado → modo auto; fila → modo plano). Em
 * fila porque o hook que trouxe o fim do turno precisa de resposta rápida.
 */
class AdvanceAssistantTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $projectId) {}

    public function handle(AssistantTasks $tasks): void
    {
        if ($project = Project::find($this->projectId)) {
            $tasks->advance($project);
        }
    }
}
