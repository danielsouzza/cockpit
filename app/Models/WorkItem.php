<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class WorkItem extends Model
{
    protected $fillable = [
        'project_work_board_id',
        'external_id',
        'title',
        'description',
        'external_status',
        'assignee_ids',
        'started',
        'synced_at',
    ];

    protected $casts = [
        'assignee_ids' => 'array',
        'started' => 'boolean',
        'synced_at' => 'datetime',
    ];

    public function board(): BelongsTo
    {
        return $this->belongsTo(ProjectWorkBoard::class, 'project_work_board_id');
    }

    public function project(): HasOneThrough
    {
        return $this->hasOneThrough(
            Project::class,
            ProjectWorkBoard::class,
            'id',
            'id',
            'project_work_board_id',
            'project_id',
        );
    }
}
