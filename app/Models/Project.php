<?php

namespace App\Models;

use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Projects\Provisioning\AndroidStack;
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
        'stack',
        'android_device',
        'path',
        'branch',
        'is_worktree',
        'vite_port',
        'claude_account_id',
        'github_integration_id',
    ];

    protected $casts = [
        'is_worktree' => 'boolean',
        'android_device' => 'array',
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

    /** Preview é a tela de um emulador; Claude usa android_* em vez de preview_*. */
    public function isAndroid(): bool
    {
        return $this->stack === AndroidStack::KEY;
    }

    /**
     * Host do preview: o `Host(...)` do docker-compose.override.yml, que dá
     * pra trocar à mão (app que acha a loja/agência pelo subdomínio). Com
     * vários (api., ws., s3.…), o do router com o nome do projeto — o que o
     * Cockpit gera —, senão `{slug}.localhost`, senão o mais curto. Sem
     * override ou sem regra, `{slug}.localhost`.
     */
    public function previewHost(): string
    {
        $default = "{$this->slug}.localhost";
        $file = "{$this->path}/docker-compose.override.yml";
        $override = is_file($file) ? file_get_contents($file) : false;

        if ($override === false || ! preg_match_all('/routers\.([a-z0-9_-]+)\.rule=Host\(`([a-z0-9.-]+\.localhost)`\)/i', $override, $m, PREG_SET_ORDER)) {
            return $default;
        }

        $hosts = collect($m)->map(fn ($r) => ['router' => strtolower($r[1]), 'host' => strtolower($r[2])]);
        $router = preg_replace('/[^a-z0-9-]/', '-', strtolower($this->slug));

        return $hosts->firstWhere('router', $router)['host']
            ?? $hosts->firstWhere('host', $default)['host']
            ?? $hosts->sortBy(fn ($h) => substr_count($h['host'], '.'))->first()['host'];
    }

    /** Conta fixa do projeto (null = principal) — ver claudeAccount(). */
    public function fixedClaudeAccount(): BelongsTo
    {
        return $this->belongsTo(ClaudeAccount::class, 'claude_account_id');
    }

    /** Conta com que o `claude` deste projeto sobe: a fixa, senão a principal. */
    public function claudeAccount(): ClaudeAccount
    {
        // O assistente segue a conta livre (ClaudeAccounts::forAssistant),
        // nunca uma conta fixa.
        if ($this->isAssistant()) {
            return app(ClaudeAccounts::class)->forAssistant();
        }

        // Instância (worktree) sem conta própria herda a do projeto principal.
        return $this->fixedClaudeAccount ?? $this->parent?->fixedClaudeAccount ?? ClaudeAccount::primary();
    }

    /** Conta do GitHub fixa do projeto (null = padrão) — ver githubAccount(). */
    public function fixedGitHubAccount(): BelongsTo
    {
        return $this->belongsTo(Integration::class, 'github_integration_id');
    }

    /**
     * Conta do GitHub deste projeto (ativa no `gh` do `claude`, PR pela tela):
     * a fixa, a do projeto principal (instância), senão a padrão.
     */
    public function githubAccount(): ?Integration
    {
        if ($this->isAssistant()) {
            return Integration::defaultGitHub();
        }

        return $this->fixedGitHubAccount ?? $this->parent?->fixedGitHubAccount ?? Integration::defaultGitHub();
    }

    /**
     * Um repositório de dentro do espaço monorepo (MonorepoService), pro
     * PullRequestService: cópia não salva com a pasta do repositório. A
     * conta do GitHub é a do projeto cadastrado nessa pasta; sem cadastro,
     * a deste espaço.
     */
    public function forRepo(string $path): self
    {
        $registered = static::query()->where('path', $path)->first();
        $repo = $this->replicate();
        $repo->path = $path;
        $repo->setRelation('parent', null);
        $repo->setRelation('fixedGitHubAccount', ($registered ?? $this)->githubAccount());

        return $repo;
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
