<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use CodeIgniter\Database\BaseConnection;

/**
 * Choferes que aparecen en viajes operativos del alcance (empresa y
 * sucursales del usuario), ordenados por apellido y nombre. Lo comparten el
 * tablero y el listado para que el filtro de chofer ofrezca siempre lo mismo.
 */
final class OperationalTripDriverOptions
{
    /**
     * @param list<int>|null $branchIds
     * @return list<array{id:int,label:string}>
     */
    public static function for(BaseConnection $db, int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $scope = $db->table('viajes_operativos')
            ->select('id')
            ->where('empresa_id', $companyId);
        if ($branchIds !== null) {
            $scope->whereIn('sucursal_id', $branchIds);
        }
        $tripIds = array_map(static fn (array $row): int => (int) $row['id'], $scope->get()->getResultArray());
        if ($tripIds === []) {
            return [];
        }

        $drivers = $db->table('viaje_operativo_asignaciones a')
            ->distinct()
            ->select('emp.id, emp.nombre, emp.apellido')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id')
            ->where('a.empresa_id', $companyId)
            ->where('a.rol', 'CHOFER')
            ->whereIn('a.viaje_id', $tripIds)
            ->orderBy('emp.apellido', 'ASC')
            ->orderBy('emp.nombre', 'ASC')
            ->orderBy('emp.id', 'ASC')
            ->get()->getResultArray();

        $options = [];
        foreach ($drivers as $driver) {
            $label = trim((string) ($driver['nombre'] ?? '') . ' ' . (string) ($driver['apellido'] ?? ''));
            if ($label === '') {
                continue;
            }
            $options[] = ['id' => (int) $driver['id'], 'label' => $label];
        }

        return $options;
    }
}
