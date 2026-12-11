<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

/**
 * Unidad de trabajo de Facturación: el borrador, el resultado de ARCA y el
 * historial se confirman o se revierten juntos.
 */
interface FacturacionUnitOfWork
{
    public function transactional(callable $operation): mixed;
}
