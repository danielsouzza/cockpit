<?php

namespace App\Http\Requests;

use App\Domain\Projects\Services\MonorepoService;
use App\Models\Project;
use Closure;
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
        $project = $this->route('project');
        $monorepo = app(MonorepoService::class);

        // Espaço monorepo (a raiz, não uma frente dele): a frente leva os
        // repositórios marcados, sempre numa branch nova com nome.
        if ($project instanceof Project && ! $project->is_worktree && $monorepo->isMonorepo($project)) {
            $available = $monorepo->sourceRepos($project);

            return [
                'existing' => ['sometimes', 'declined'],
                'name' => ['required', 'string', 'max:40', 'regex:/^[a-zA-Z0-9 _-]+$/'],
                'repos' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail) use ($available) {
                    $unknown = array_diff(array_map('strval', $value), $available);
                    if ($unknown !== []) {
                        $fail('Repositório fora do espaço: '.implode(', ', $unknown).'.');
                    }
                }],
                'repos.*' => ['string'],
            ];
        }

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
