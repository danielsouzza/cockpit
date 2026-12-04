<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentSession extends Model
{
    use HasFactory;

    public const STATUS_IDLE = 'idle';

    public const STATUS_RUNNING = 'running';

    public const STATUS_AWAITING_REVIEW = 'awaiting_review';

    public const STATUS_NEEDS_INPUT = 'needs_input';

    /**
     * Initial permission mode passed as a flag when agent-runner spawns
     * the pty. After that, mode switching is native to the CLI
     * (Shift+Tab inside the terminal) — Cockpit has no further say in it.
     */
    public const PERMISSION_MODES = ['default', 'acceptEdits', 'plan', 'auto', 'bypassPermissions'];

    protected $fillable = [
        'project_id',
        'claude_session_id',
        'permission_mode',
        'transcript_path',
        'prompt',
        'status',
        'summary',
        'activity',
        'claude_account_id',
        'limited_at',
        'restart_pending',
        'direct_at',
        'last_message',
        'context_tokens',
        'files_changed',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'files_changed' => 'array',
        'context_tokens' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'limited_at' => 'datetime',
        'direct_at' => 'datetime',
        'restart_pending' => 'boolean',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
