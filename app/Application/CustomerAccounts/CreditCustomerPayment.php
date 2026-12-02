<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Acredita un cobro diferido (#588).
 *
 * Es el camino de una transferencia que se verificó o de un cheque que se
 * recibió: hasta entonces el cobro estaba anotado pero no impactaba en la
 * cuenta corriente. Al acreditarlo se revalida cada imputación contra el
 * documento —que pudo haber cambiado de saldo mientras tanto— y recién ahí se
 * asienta el haber y las diferencias de cambio (`CustomerPaymentLedger`).
 */
final class CreditCustomerPayment
{
    public function __construct(private readonly CustomerPaymentLedger $ledger)
    {
    }

    public function execute(ActorContext $actor, int $paymentId): int
    {
        $companyId = CustomerAccountAccess::cobrar($actor);

        return $this->ledger->credit($actor, $companyId, $paymentId);
    }
}
