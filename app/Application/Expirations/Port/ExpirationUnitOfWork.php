<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

/**
 * Frontera transaccional de vencimientos. El caso de uso de revisión de una
 * regularización es el dueño: crear la nueva versión, marcar la propuesta y
 * registrar la auditoría se confirman o revierten juntos.
 */
interface ExpirationUnitOfWork
{
    public function transactional(callable $operation): mixed;
}
