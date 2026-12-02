<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Identity\ActorContext;

/**
 * Registra un cobro suelto de cliente (#588), sin recibo.
 *
 * El cobro se anota en su propia moneda, con la cotización congelada del
 * momento. Si se imputa contra documentos, tiene que ser en la misma moneda de
 * la deuda: no se compensan monedas distintas. Lo que no se imputa queda como
 * anticipo, es decir, saldo a favor del cliente en esa moneda. Las reglas
 * económicas viven en `CustomerPaymentLedger`, que también usa el recibo.
 */
final class RegisterCustomerPayment
{
    public function __construct(private readonly CustomerPaymentLedger $ledger)
    {
    }

    public function execute(ActorContext $actor, RegisterCustomerPaymentCommand $command): int
    {
        $companyId = CustomerAccountAccess::cobrar($actor);

        return $this->ledger->register($actor, $companyId, $command);
    }
}
