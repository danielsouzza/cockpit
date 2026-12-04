<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Approvals;
use App\Models\Approval;
use App\Models\Setting;

/**
 * Pedidos dos projetos (plano, permissão, pergunta) repassados pelo
 * assistente: com a chave ligada em Configurações, ele conta o pedido ao
 * usuário (no Cockpit ou no WhatsApp) e responde quando o usuário manda,
 * pelo mesmo caminho do modal (Approvals::answer). Desligada, o pedido só
 * se responde no modal.
 */
class ApprovalRelay
{
    public const SETTING = 'assistant.answer_approvals';

    /** Plano maior que isso vai cortado pro assistente (o inteiro fica no modal). */
    public const PLAN_LIMIT = 6000;

    public static function enabled(): bool
    {
        return (bool) Setting::get(self::SETTING, false);
    }

    public static function setEnabled(bool $on): void
    {
        Setting::put(self::SETTING, $on);
    }

    /** O pedido como o modal vê, com o plano longo cortado. */
    public static function present(Approval $approval): array
    {
        $data = Approvals::present($approval);
        $plan = $data['payload']['tool_input']['plan'] ?? null;

        if (is_string($plan) && mb_strlen($plan) > self::PLAN_LIMIT) {
            $data['payload']['tool_input']['plan'] = mb_substr($plan, 0, self::PLAN_LIMIT)
                .'[… plano cortado: '.mb_strlen($plan).' caracteres, o resto está no modal do Cockpit]';
        }

        return $data;
    }
}
