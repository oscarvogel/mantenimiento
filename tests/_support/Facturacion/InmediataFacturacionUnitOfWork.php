<?php

declare(strict_types=1);

namespace Tests\Support\Facturacion;

use App\Application\Facturacion\Port\FacturacionUnitOfWork;

final class InmediataFacturacionUnitOfWork implements FacturacionUnitOfWork
{
    public int $calls = 0;

    public function transactional(callable $operation): mixed
    {
        $this->calls++;

        return $operation();
    }
}
