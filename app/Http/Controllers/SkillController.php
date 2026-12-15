<?php

namespace App\Http\Controllers;

use App\Models\Skill;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SkillController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Skills', ['skills' => $this->summaries()]);
    }

    public function catalog(): JsonResponse
    {
        return response()->json($this->summaries());
    }

    public function show(Skill $skill): JsonResponse
    {
        return response()->json($skill->only('id', 'name', 'description', 'instructions'));
    }

    public function store(Request $request): RedirectResponse
    {
        Skill::create($this->validateSkill($request));

        return to_route('skills.index');
    }

    public function update(Request $request, Skill $skill): RedirectResponse
    {
        $skill->update($this->validateSkill($request, $skill));

        return to_route('skills.index');
    }

    public function destroy(Skill $skill): RedirectResponse
    {
        $skill->delete();

        return to_route('skills.index');
    }

    private function summaries(): Collection
    {
        return Skill::query()->orderBy('name')->get(['id', 'name', 'description']);
    }

    private function validateSkill(Request $request, ?Skill $skill = null): array
    {
        $unique = Rule::unique('skills', 'name');
        if ($skill) {
            $unique->ignore($skill);
        }

        return $request->validate([
            'name' => ['required', 'string', 'max:100', $unique],
            'description' => ['required', 'string', 'max:240'],
            'instructions' => ['required', 'string', 'max:100000'],
        ]);
    }
}
