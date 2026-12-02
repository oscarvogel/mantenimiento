<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Confirma un recibo en borrador (#536): reserva el número correlativo y
 * registra cada medio como un cobro del libro de cobranzas (#588), con las
 * imputaciones pedidas repartidas entre los medios de la misma moneda.
 *
 * El efectivo, el cheque físico y la transferencia ya verificada impactan en
 * el acto; el eCheq y la transferencia sin verificar quedan diferidos.
 */
final class ConfirmCustomerReceipt
{
    public function __construct(private readonly ReceiptSettlement $settlement)
    {
    }

    public function execute(ActorContext $actor, int $receiptId): int
    {
        $companyId = CustomerReceiptAccess::confirm($actor);

        return $this->settlement->confirm($actor, $companyId, CustomerReceiptAccess::branches($actor), $receiptId);
    }
}
