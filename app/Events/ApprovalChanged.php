<?php

namespace App\Events;

use App\Models\Approval;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Pedido de aprovação criado, respondido, expirado ou cancelado. Evento
 * comum (o ApprovalUpdated é só broadcast, pro navegador): é a porta pros
 * canais de fora (Telegram) mostrarem e fecharem o pedido.
 */
class ApprovalChanged
{
    use Dispatchable, SerializesModels;

    public function __construct(public Approval $approval) {}
}
