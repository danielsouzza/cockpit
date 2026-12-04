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

    protected $fillable = ['slug', 'name', 'is_primary', 'limited_until', 'limit_message', 'usage', 'usage_at'];

    protected $casts = ['is_primary' => 'boolean', 'limited_until' => 'datetime', 'usage' => 'array', 'usage_at' => 'datetime'];

    /** Janelas de uso que o Claude Code informa (rate_limit_event). */
    public const WINDOWS = ['five_hour', 'seven_day'];

    public function isLimited(): bool
    {
        return $this->limited_until !== null && $this->limited_until->isFuture();
    }

    /**
     * Janelas ainda valendo (a que já virou zerou de verdade, então some):
     * ['five_hour' => ['utilization' => 0.72, 'resets_at' => epoch, ...]].
     *
     * @return array<string, array<string, mixed>>
     */
    public function currentUsage(): array
    {
        $now = now()->timestamp;

        return array_filter($this->usage ?? [], fn (array $w) => $w['resets_at'] > $now);
    }

    /** Fração usada da janela mais apertada (0 sem uso conhecido). */
    public function usedShare(): float
    {
        return (float) max([0.0, ...array_map(fn ($w) => (float) $w['utilization'], $this->currentUsage())]);
    }

    /**
     * Janela perto do fim (uso ou limiar de aviso do servidor a partir de
     * cockpit.context.precompact_at): o reset dela, que identifica a
     * janela; null se nenhuma está.
     */
    public function nearEndWindow(): ?int
    {
        $at = (float) config('cockpit.context.precompact_at');
        $near = array_filter($this->currentUsage(), fn ($w) => max((float) $w['utilization'], (float) ($w['surpassed_threshold'] ?? 0)) >= $at);

        return $near === [] ? null : (int) min(array_column($near, 'resets_at'));
    }

    /** "5h: 72% · semana: 20%" (null sem uso conhecido). */
    public function usageLabel(): ?string
    {
        $labels = ['five_hour' => '5h', 'seven_day' => 'semana'];
        $parts = [];

        foreach ($this->currentUsage() as $name => $w) {
            $parts[] = $labels[$name].': '.round((float) $w['utilization'] * 100).'%';
        }

        return $parts === [] ? null : implode(' · ', $parts);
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
