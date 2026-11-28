<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreInstanceRequest extends FormRequest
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
            // Existing-branch mode: name defaults to the branch's own.
            'existing' => ['boolean'],
            'name' => ['required_unless:existing,true', 'nullable', 'string', 'max:40', 'regex:/^[a-zA-Z0-9 _-]+$/'],
            // Ends up as a git argument — a leading "-" would be read as
            // an option. Whether the ref actually exists is checked by
            // WorktreeInstanceService (branch names aren't ASCII-only,
            // e.g. "origin/Cobrança-Financeiro").
            'base' => ['required_if:existing,true', 'nullable', 'string', 'max:255', 'not_regex:/^-/'],
        ];
    }
}
