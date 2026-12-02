<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Anula un recibo confirmado (#536): cada cobro del recibo se revierte con su
 * contraasiento y sus diferencias de cambio, en la moneda original.
 *
 * No se puede anular si un cheque ya fue depositado, endosado, acreditado o
 * rechazado, o si una transferencia fue conciliada: eso pertenece a Tesorería
 * (#537/#538) y anularlo dejaría dos circuitos inconsistentes.
 */
final class AnnullCustomerReceipt
{
    public function __construct(private readonly ReceiptSettlement $settlement)
    {
    }

    public function execute(ActorContext $actor, int $receiptId, string $reason): void
    {
        $companyId = CustomerReceiptAccess::cancel($actor);
        $this->settlement->annul($actor, $companyId, CustomerReceiptAccess::branches($actor), $receiptId, $reason);
    }
}
