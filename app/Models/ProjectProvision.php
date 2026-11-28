<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectProvision extends Model
{
    protected $fillable = [
        'source', 'template', 'repository', 'branch', 'name', 'slug', 'path',
        'options', 'status', 'step', 'log', 'error', 'project_id',
    ];

    protected $casts = [
        'options' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return data_get($this->options, $key, $default);
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }
}
