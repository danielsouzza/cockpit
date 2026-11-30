<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    use HasFactory;

    public const KIND_PROJECT = 'project';

    /** The voice assistant's own folder — see AssistantWorkspace. */
    public const KIND_ASSISTANT = 'assistant';

    protected $fillable = [
        'team_id',
        'parent_project_id',
        'name',
        'slug',
        'kind',
        'path',
        'branch',
        'is_worktree',
        'vite_port',
    ];

    protected $casts = [
        'is_worktree' => 'boolean',
    ];

    /**
     * Everything except the assistant. Not a global scope on purpose:
     * hooks, spawns and relations (agentSession->project) must still
     * find the assistant's row — only lists hide it.
     */
    public function scopeUserProjects(Builder $query): Builder
    {
        return $query->where('kind', '!=', self::KIND_ASSISTANT);
    }

    public function isAssistant(): bool
    {
        return $this->kind === self::KIND_ASSISTANT;
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'parent_project_id');
    }

    public function instances(): HasMany
    {
        return $this->hasMany(Project::class, 'parent_project_id');
    }

    public function agentSessions(): HasMany
    {
        return $this->hasMany(AgentSession::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class)->withPivot('service_database_id')->withTimestamps();
    }

    public function workBoards(): HasMany
    {
        return $this->hasMany(ProjectWorkBoard::class);
    }

    /**
     * Most recent agent session, used to derive the project's status badge.
     */
    public function latestSession(): HasOne
    {
        return $this->hasOne(AgentSession::class)->latestOfMany();
    }
}
