<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Approvals;
use App\Models\Approval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * Lado da tela: o modal global lista os pedidos pendentes e responde.
 * JSON (fetch) — erros de validação voltam 422 aqui mesmo.
 */
class ApprovalController extends Controller
{
    public function __construct(private Approvals $approvals) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'approvals' => Approval::query()->pending()->with('project')->oldest()->get()->map(fn (Approval $a) => Approvals::present($a))->values(),
        ]);
    }

    public function answer(Request $request, Approval $approval): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'decision' => ['nullable', 'in:allow,deny,terminal'],
            'message' => ['nullable', 'string', 'max:2000'],
            'suggestion' => ['nullable', 'integer', 'min:0'],
            'answers' => ['nullable', 'array'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        try {
            $this->approvals->answer($approval, $validator->validated());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['approval' => Approvals::present($approval->fresh())]);
    }
}
