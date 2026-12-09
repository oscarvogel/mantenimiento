<?php

declare(strict_types=1);

namespace App\Application\WorkOrders\Port;

/**
 * Registro del vínculo entre una OT y el neumático que la originó.
 *
 * La tabla `orden_neumaticos` pertenece a WorkOrders: el vínculo se escribe en
 * la misma transacción que la orden, para que no exista una sin la otra.
 */
interface WorkOrderNeumaticLinks
{
    public function record(int $companyId, int $workOrderId, int $neumaticId, string $reason, int $actorUserId): void;
}
