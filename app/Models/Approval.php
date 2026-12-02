<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um agente esperando o usuário: permissão de ferramenta, pergunta
 * (AskUserQuestion) ou aprovação de plano (ExitPlanMode). O hook do
 * projeto fica bloqueado consultando esta linha até ela sair de pending.
 */
class Approval extends Model
{
    public const KINDS = ['permission', 'question', 'plan'];

    public const PENDING = 'pending';

    public const ANSWERED = 'answered';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    /**
     * Espelha o default da coluna: sem isso o model recém-criado fica com
     * status null em memória e o broadcast da criação sai sem "pending"
     * (o modal descarta e só mostra ao recarregar).
     */
    protected $attributes = ['status' => self::PENDING];

    protected $fillable = ['project_id', 'agent_session_id', 'kind', 'tool_name', 'payload', 'status', 'hook_output', 'answered_at'];

    protected $casts = [
        'payload' => 'array',
        'hook_output' => 'array',
        'answered_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::PENDING);
    }
}
