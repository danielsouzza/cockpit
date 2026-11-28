<?php

namespace App\Http\Requests;

use App\Models\AgentSession;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSessionRequest extends FormRequest
{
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
            'permission_mode' => ['nullable', Rule::in(AgentSession::PERMISSION_MODES)],
        ];
    }
}
