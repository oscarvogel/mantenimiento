<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\Port;

/**
 * Resuelve el tipo de servicio del catálogo único de mantenimiento por código.
 *
 * La gomería no puede inventar ni duplicar un servicio: si el catálogo no
 * tiene el tipo activo, la operación se detiene con un error humano antes de
 * escribir la orden.
 */
interface WorkOrderServiceTypes
{
    public function activeIdByCode(int $companyId, string $code): ?int;
}
