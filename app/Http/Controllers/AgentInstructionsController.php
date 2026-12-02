<?php

namespace App\Http\Controllers;

use App\Domain\Agents\AgentInstructions;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Instruções dos agentes: o CLAUDE.md global (Configurações) e a lista do
 * que o agente de um espaço lê (menu do espaço). JSON — as duas telas
 * buscam sob demanda.
 */
class AgentInstructionsController extends Controller
{
    public function __construct(private AgentInstructions $instructions) {}

    public function show(): JsonResponse
    {
        try {
            return response()->json($this->instructions->global());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function update(Request $request): JsonResponse
    {
        // JSON pra tela (fetch): erro de validação volta 422 aqui mesmo — fora
        // de api/* o handler padrão redirecionaria.
        $validator = Validator::make($request->all(), [
            // Vazio vale (apaga as instruções); max em caracteres (o runner confere os bytes).
            'content' => ['present', 'nullable', 'string', 'max:'.AgentInstructions::MAX_BYTES],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }

        try {
            return response()->json($this->instructions->saveGlobal((string) ($validator->validated()['content'] ?? '')));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function project(Project $project): JsonResponse
    {
        return response()->json($this->instructions->chain($project));
    }
}
