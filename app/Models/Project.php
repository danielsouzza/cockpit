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
        'claude_account_id',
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

    /** Conta fixa do projeto (null = principal) — ver claudeAccount(). */
    public function fixedClaudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class, 'claude_account_id');
    }

    /** Conta com que o `claude` deste projeto sobe: a fixa, senão a principal. */
    public function claudeAccount(): ClaudeAccount
    {
        if ($this->isAssistant()) {
            return ClaudeAccount::primary();
        }

        // Instância (worktree) sem conta própria herda a do projeto principal.
        return $this->fixedClaudeAccount ?? $this->parent?->fixedClaudeAccount ?? ClaudeAccount::primary();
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
