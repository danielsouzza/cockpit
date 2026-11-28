<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um quadro da tela Workspace — o terminal do Claude de uma pasta
 * (projeto ou instância). Retângulo de células (x, y, width, height)
 * numa matriz COLUMNS × ROWS; quem encaixa é o front
 * (resources/js/Components/workspace/gridLayout.js), aqui só guarda.
 */
class WorkspacePane extends Model
{
    public const COLUMNS = 12;

    public const ROWS = 4;

    protected $fillable = ['project_id', 'position', 'x', 'y', 'width', 'height', 'pinned'];

    protected $casts = [
        'pinned' => 'boolean',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
