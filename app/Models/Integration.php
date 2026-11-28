<?php

namespace App\Models;

use App\Domain\Integrations\Contracts\IntegrationDriver;
use App\Domain\Integrations\Drivers\ClickUpDriver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class Integration extends Model
{
    protected $fillable = ['driver', 'name', 'credentials', 'external_user_id'];

    protected $casts = [
        'credentials' => 'encrypted',
    ];

    /**
     * Drivers que alimentam quadros de tarefas. `github` também vive
     * nesta tabela (mesma tela, mesmo credentials criptografado), mas é
     * só credencial do editor — não tem lista pra vincular a projeto.
     */
    public const BOARD_DRIVERS = ['clickup'];

    public function scopeBoards(Builder $query): Builder
    {
        return $query->whereIn('driver', self::BOARD_DRIVERS);
    }

    public function workBoards(): HasMany
    {
        return $this->hasMany(ProjectWorkBoard::class);
    }

    /**
     * `driver` selects the implementation; add a new integration
     * (Trello, Jira, Linear) by adding one line here and a class that
     * implements IntegrationDriver — nothing else in this file, the
     * sync job, the controllers, or the frontend needs to change.
     */
    public function driver(): IntegrationDriver
    {
        return match ($this->driver) {
            'clickup' => new ClickUpDriver($this),
            default => throw new RuntimeException("Driver desconhecido: {$this->driver}"),
        };
    }
}
