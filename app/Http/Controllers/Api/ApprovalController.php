<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Approvals;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Lado do hook (scripts/cockpit-hook.php, token do Cockpit): cria o
 * pedido, consulta até ter resposta, desiste (timeout) e avisa quando a
 * ferramenta rodou — sinal de que foi respondido no próprio terminal.
 */
class ApprovalController extends Controller
{
    public function __construct(private Approvals $approvals) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project_path' => ['required', 'string'],
            'kind' => ['required', Rule::in(Approval::KINDS)],
            'tool_name' => ['required', 'string', 'max:120'],
            'payload' => ['present', 'array'],
        ]);

        $project = Project::where('path', $data['project_path'])->first();
        if (! $project) {
            return response()->json(['message' => "Projeto desconhecido: {$data['project_path']}"], 404);
        }

        $approval = $this->approvals->create($project, $data['kind'], $data['tool_name'], $data['payload']);

        return response()->json(['id' => $approval->id], 201);
    }

    public function show(Approval $approval): JsonResponse
    {
        return response()->json(['status' => $approval->status, 'hook_output' => $approval->hook_output]);
    }

    public function expire(Approval $approval): JsonResponse
    {
        $this->approvals->expire($approval);

        return response()->json(['status' => $approval->fresh()->status]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'project_path' => ['required', 'string'],
            'tool_name' => ['required', 'string', 'max:120'],
            'tool_input' => ['present', 'array'],
        ]);

        if ($project = Project::where('path', $data['project_path'])->first()) {
            $this->approvals->resolveFromTerminal($project, $data['tool_name'], $data['tool_input']);
        }

        return response()->json(['ok' => true]);
    }
}
