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

    protected $fillable = ['project_id', 'instruction', 'next_step', 'status', 'reply', 'finished_at'];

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
