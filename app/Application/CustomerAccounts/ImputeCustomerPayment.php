<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Imputa a documentos lo que un recibo confirmado todavía tiene sin imputar
 * (#536). No crea otro haber: agrega imputaciones a los cobros del recibo de la
 * misma moneda que cada documento, con su diferencia de cambio.
 */
final class ImputeCustomerPayment
{
    public function __construct(private readonly ReceiptSettlement $settlement)
    {
    }

    public function execute(ActorContext $actor, ImputeCustomerPaymentCommand $command): void
    {
        $companyId = CustomerReceiptAccess::impute($actor);
        $this->settlement->impute($actor, $companyId, CustomerReceiptAccess::branches($actor), $command->receiptId, $command->imputations);
    }
}
