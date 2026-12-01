<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conta do Claude Code. "default" é a ~/.claude (mesma do Claude do
 * host); as outras vivem em pastas próprias no agent-runner.
 */
class ClaudeAccount extends Model
{
    public const DEFAULT = 'default';

    protected $fillable = ['slug', 'name', 'is_primary', 'limited_until', 'limit_message'];

    protected $casts = ['is_primary' => 'boolean', 'limited_until' => 'datetime'];

    public function isLimited(): bool
    {
        return $this->limited_until !== null && $this->limited_until->isFuture();
    }

    /** Garante a conta default (primeiro uso) e devolve a principal. */
    public static function primary(): self
    {
        $default = static::query()->firstOrCreate(['slug' => self::DEFAULT], ['name' => 'Conta atual', 'is_primary' => true]);

        return static::query()->where('is_primary', true)->first() ?? tap($default)->update(['is_primary' => true]);
    }

    public function isDefault(): bool
    {
        return $this->slug === self::DEFAULT;
    }

    /** Espaços com esta conta fixa (os sem conta seguem a principal). */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class, 'claude_account_id');
    }
}
