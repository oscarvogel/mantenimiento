<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\WorkOrders\Port\WorkOrderEquipmentDirectory;
use CodeIgniter\Database\BaseConnection;

/**
 * Lee empresa y sucursal del equipo directamente de `equipos`.
 *
 * No filtra por estado: un neumático puede volver de una unidad dada de baja y
 * la OT debe quedar en el historial del equipo al que estuvo colocado. Sí
 * respeta la baja lógica, porque un equipo eliminado ya no tiene historia
 * operativa válida.
 */
final readonly class CodeIgniterWorkOrderEquipmentDirectory implements WorkOrderEquipmentDirectory
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function find(int $equipmentId): ?array
    {
        if ($equipmentId <= 0) {
            return null;
        }

        $row = $this->database->table('equipos')
            ->select('empresa_id, sucursal_id')
            ->where('id', $equipmentId)
            ->where('deleted_at', null)
            ->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        return [
            'companyId' => (int) $row['empresa_id'],
            'branchId' => (int) $row['sucursal_id'],
        ];
    }
}
