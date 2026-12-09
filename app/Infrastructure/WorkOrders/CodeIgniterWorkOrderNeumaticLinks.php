<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\WorkOrders\Port\WorkOrderNeumaticLinks;
use CodeIgniter\Database\BaseConnection;

/**
 * Escribe el vínculo OT-neumático en `orden_neumaticos`.
 *
 * Solo inserta: el vínculo es append-only y el único de la tabla impide
 * duplicar una orden para el mismo neumático.
 */
final readonly class CodeIgniterWorkOrderNeumaticLinks implements WorkOrderNeumaticLinks
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function record(int $companyId, int $workOrderId, int $neumaticId, string $reason, int $actorUserId): void
    {
        $this->database->table('orden_neumaticos')->insert([
            'empresa_id' => $companyId,
            'orden_id' => $workOrderId,
            'neumatico_id' => $neumaticId,
            'motivo' => mb_substr(trim($reason), 0, 255),
            'created_at' => date('Y-m-d H:i:s'),
            'created_by' => $actorUserId,
        ]);
    }
}
