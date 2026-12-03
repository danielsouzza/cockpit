<?php

namespace App\Domain\Assistant\Channels\Contracts;

use App\Models\Approval;

/**
 * Canal que mostra os pedidos dos agentes (permissão, pergunta, plano)
 * com botões pra responder de lá. Opcional: o WhatsApp não tem botões.
 */
interface HandlesApprovals
{
    /** Pedido novo, ainda pendente. */
    public function sendApproval(Approval $approval): void;

    /** Pedido resolvido (aqui, no Cockpit, no terminal) ou expirado. */
    public function closeApproval(Approval $approval): void;
}
