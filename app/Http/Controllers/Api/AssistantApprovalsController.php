<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantTurn;
use App\Http\Controllers\Controller;
use App\Models\Approval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Ferramentas pedidos_pendentes e responder_pedido do MCP projects: o
 * assistente lista e responde os pedidos dos projetos quando o usuário
 * manda, se a chave estiver ligada (ApprovalRelay).
 */
class AssistantApprovalsController extends Controller
{
    private const OFF = 'Responder pedidos pelo assistente está desligado em Configurações → Assistente. O usuário responde no modal do Cockpit.';

    public function index(): JsonResponse
    {
        if (! ApprovalRelay::enabled()) {
            return response()->json(['message' => self::OFF], 403);
        }

        $approvals = Approval::query()->pending()->with('project')->oldest('id')->get();

        return response()->json(['approvals' => $approvals->map(fn (Approval $a) => ApprovalRelay::present($a))->values()]);
    }

    public function answer(Request $request, Approval $approval, Approvals $approvals): JsonResponse
    {
        if (! ApprovalRelay::enabled()) {
            return response()->json(['message' => self::OFF], 403);
        }

        $decision = $request->input('decision');
        $answers = $request->input('answers');

        if (! in_array($decision, ['allow', 'deny'], true)) {
            return response()->json(['message' => 'decision deve ser allow ou deny.'], 422);
        }

        // Aprovar é do usuário; recusar (mais seguro) o assistente pode quando ele mandar.
        if ($decision === 'allow' && ! AssistantTurn::fromUser()) {
            return response()->json(['message' => AssistantTurn::REFUSAL], 403);
        }

        if ($approval->kind === 'question' && $decision === 'allow' && (! is_array($answers) || $answers === [])) {
            return response()->json(['message' => 'Pergunta precisa das respostas (answers: {pergunta: resposta}).'], 422);
        }

        try {
            $approvals->answer($approval, array_filter([
                'decision' => $decision,
                'message' => is_string($request->input('message')) ? $request->input('message') : null,
                'suggestion' => is_int($request->input('suggestion')) ? $request->input('suggestion') : null,
                'answers' => is_array($answers) ? $answers : null,
            ], fn ($v) => $v !== null));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['result' => $this->result($approval->fresh('project'), $decision)]);
    }

    private function result(Approval $approval, string $decision): string
    {
        $project = $approval->project->name;

        return match (true) {
            $approval->kind === 'plan' && $decision === 'allow' => "Plano aprovado: o projeto {$project} vai reabrir no modo auto e executar.",
            $approval->kind === 'plan' => "Plano recusado: o projeto {$project} segue planejando com o comentário.",
            $approval->kind === 'question' => "Respondido: o projeto {$project} segue com as respostas.",
            $decision === 'allow' => "Permitido: o projeto {$project} segue.",
            default => "Negado: o projeto {$project} foi avisado.",
        };
    }
}
