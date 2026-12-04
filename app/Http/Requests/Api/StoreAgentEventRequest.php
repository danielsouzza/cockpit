<?php

namespace App\Http\Requests\Api;

use App\Models\AgentSession;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAgentEventRequest extends FormRequest
{
    /**
     * Authorization is handled by the cockpit.hook middleware (shared secret),
     * not per-user — any request that reaches here already passed the token check.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'project_path' => ['required', 'string'],
            'session_id' => ['required', 'string'],
            'status' => ['required', Rule::in([
                AgentSession::STATUS_RUNNING,
                AgentSession::STATUS_AWAITING_REVIEW,
                AgentSession::STATUS_NEEDS_INPUT,
                AgentSession::STATUS_IDLE,
            ])],
            'summary' => ['nullable', 'string'],
            'activity' => ['nullable', 'string', 'max:200'],
            'last_message' => ['nullable', 'string', 'max:200000'],
            'context_tokens' => ['nullable', 'integer', 'min:0'],
            'files_changed' => ['nullable', 'array'],
            'files_changed.*' => ['string'],
            'hook_event' => ['nullable', 'string', 'max:40'],
            // Passo do assistente (PreToolUse): o dock mostra, não vai pro banco.
            'step' => ['nullable', 'array'],
            'step.tool' => ['required_with:step', 'string', 'max:200'],
            'step.input' => ['nullable', 'array'],
            'step.narration' => ['nullable', 'string', 'max:2000'],
            'step.thinking' => ['nullable', 'string', 'max:4000'],
            // Cron que o assistente criou ou apagou (AssistantCrons).
            'cron' => ['nullable', 'array'],
            'cron.action' => ['required_with:cron', 'in:created,deleted'],
            'cron.id' => ['required_with:cron', 'string', 'max:100'],
            'cron.cron' => ['nullable', 'string', 'max:100'],
            'cron.prompt' => ['nullable', 'string', 'max:4000'],
            'cron.recurring' => ['nullable', 'boolean'],
            'cron.human' => ['nullable', 'string', 'max:200'],
            'cron.next_fire_at' => ['nullable', 'integer'],
        ];
    }
}
