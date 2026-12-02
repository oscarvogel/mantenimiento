<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Acredita un medio que quedó diferido al confirmar el recibo (#536): una
 * transferencia que se verificó o un eCheq que se aceptó.
 *
 * Es la acreditación del cobro de #588: revalida las imputaciones y asienta el
 * haber una sola vez. Depositar, endosar o acreditar en el banco no pasa por
 * acá ni genera otro haber: es tesorería (#537/#538).
 */
final class AccreditReceiptInstrument
{
    public function __construct(private readonly ReceiptSettlement $settlement)
    {
    }

    public function execute(ActorContext $actor, int $receiptId, int $instrumentId): void
    {
        $companyId = CustomerReceiptAccess::confirm($actor);
        $this->settlement->accredit($actor, $companyId, CustomerReceiptAccess::branches($actor), $receiptId, $instrumentId);
    }
}
