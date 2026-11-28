<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * "Este projeto puxa tarefas desta lista do ClickUp" — o link entre um
 * projeto e uma lista de uma integração. Um projeto pode ter vários
 * (sprint atual + backlog geral, por exemplo).
 */
class ProjectWorkBoard extends Model
{
    protected $fillable = ['project_id', 'integration_id', 'external_list_id', 'name', 'last_synced_at'];

    protected $casts = [
        'last_synced_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function workItems(): HasMany
    {
        return $this->hasMany(WorkItem::class);
    }
}
