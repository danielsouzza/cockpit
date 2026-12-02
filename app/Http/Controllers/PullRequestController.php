<?php

namespace App\Http\Controllers;

use App\Domain\Projects\Services\MonorepoService;
use App\Domain\Projects\Services\PullRequestService;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JSON puro (fetch do diálogo "Gerar PR"), não Inertia — o resultado é
 * um link pra mostrar no próprio diálogo, não uma navegação.
 *
 * Espaço monorepo: `repo` diz de qual repositório de dentro é o PR.
 */
class PullRequestController extends Controller
{
    public function __construct(private readonly PullRequestService $pullRequests, private readonly MonorepoService $monorepo) {}

    public function show(Request $request, Project $project): JsonResponse
    {
        try {
            $project = $this->target($request, $project);

            if ($request->filled('base')) {
                return response()->json(['commits' => $this->pullRequests->commitsAhead($project, $request->string('base'))]);
            }

            return response()->json($this->pullRequests->context($project));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function store(Request $request, Project $project): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:65000'],
            'base' => ['required', 'string', 'max:255', 'not_regex:/^-/'],
            'reviewers' => ['array'],
            'reviewers.*' => ['string', 'max:100'],
            'draft' => ['boolean'],
            'repo' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            return response()->json($this->pullRequests->create(
                $this->target($request, $project),
                $data['title'],
                $data['body'] ?? null,
                $data['base'],
                $data['reviewers'] ?? [],
                $data['draft'] ?? false,
            ));
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /** O próprio projeto, ou o repositório escolhido do espaço monorepo. */
    private function target(Request $request, Project $project): Project
    {
        if (! $this->monorepo->isMonorepo($project)) {
            return $project;
        }

        $repo = $request->input('repo');

        if (! is_string($repo) || $repo === '') {
            throw new \InvalidArgumentException('Escolha o repositório do PR.');
        }

        return $project->forRepo($this->monorepo->repoPath($project, $repo));
    }
}
