<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Anula un cobro de cliente (#588).
 *
 * Anular no borra nada: marca el cobro y libera su clave de idempotencia, y
 * deja el contraasiento que restituye la deuda en la moneda original. Si el
 * cobro impactó en el libro, también se revierten las diferencias de cambio
 * asociadas, con los mismos importes y en el mismo sentido inverso.
 */
final class AnnulCustomerPayment
{
    public function __construct(private readonly CustomerPaymentLedger $ledger)
    {
    }

    public function execute(ActorContext $actor, int $paymentId, string $reason): int
    {
        $companyId = CustomerAccountAccess::cobrar($actor);

        return $this->ledger->annul($actor, $companyId, $paymentId, $reason);
    }
}
