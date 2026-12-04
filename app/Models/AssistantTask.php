<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um pedido do assistente a um projeto. Ver
 * App\Domain\Assistant\AssistantTasks pro ciclo (marcador, subagente,
 * resposta).
 */
class AssistantTask extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    // Modo plano (mode = "plan"): queued (projeto ocupado, espera o turno
    // acabar) → planning (reaberto em modo plano) → approved (aprovado no
    // modal; reabre no auto no fim do turno) → executing → done.
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PLANNING = 'planning';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_EXECUTING = 'executing';

    // Fechada pelo usuário (via assistente) sem resposta: sai da faixa do
    // dock e da fila, e uma marca de concluída atrasada não a reabre.
    public const STATUS_CANCELLED = 'cancelled';

    public const MODE_PLAN = 'plan';

    /** Status em que a marca de concluída na resposta fecha a tarefa. */
    public const ANSWERABLE = [self::STATUS_PENDING, self::STATUS_PLANNING, self::STATUS_EXECUTING];

    protected $fillable = ['project_id', 'instruction', 'next_step', 'mode', 'status', 'reply', 'finished_at'];

    protected $casts = ['finished_at' => 'datetime'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Marca que abre a resposta do projeto: `[Cockpit #12]`. */
    public function marker(): string
    {
        return "[Cockpit #{$this->id}]";
    }
}
