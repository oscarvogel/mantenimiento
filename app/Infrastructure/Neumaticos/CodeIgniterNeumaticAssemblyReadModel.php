<?php

declare(strict_types=1);

namespace App\Infrastructure\Neumaticos;

use App\Application\Neumaticos\Port\NeumaticAssemblyReadModel;
use App\Domain\Neumaticos\NeumaticStatus;
use CodeIgniter\Database\BaseConnection;

/**
 * Lecturas del armado del camión: colocaciones activas por equipo y neumáticos
 * disponibles para asignar. No escribe en ninguna tabla.
 */
final class CodeIgniterNeumaticAssemblyReadModel implements NeumaticAssemblyReadModel
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function activePlacements(int $companyId, array $equipmentIds): array
    {
        if ($equipmentIds === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $equipmentIds)));

        $rows = $this->database->table('neumatico_colocaciones c')
            ->select('c.equipo_id, c.lugar, c.lado, c.posicion, c.boton, c.fecha_colocacion, c.km_colocacion, '
                . 'n.id AS neumatico_id, n.numero, n.estado')
            ->join('neumaticos n', 'n.id = c.neumatico_id AND n.empresa_id = c.empresa_id', 'inner')
            ->where('c.empresa_id', $companyId)
            ->where('c.activa', 1)
            ->whereIn('c.equipo_id', $ids)
            ->orderBy('c.lugar', 'ASC')
            ->orderBy('c.lado', 'ASC')
            ->orderBy('c.posicion', 'ASC')
            ->orderBy('c.id', 'ASC')
            ->get()->getResultArray();

        $placements = [];
        foreach ($rows as $row) {
            $placements[(int) $row['equipo_id']][] = [
                'neumaticoId' => (int) $row['neumatico_id'],
                'number' => (string) $row['numero'],
                'status' => (string) $row['estado'],
                'axle' => (int) $row['lugar'],
                'side' => (string) $row['lado'],
                'slot' => (string) $row['posicion'],
                'button' => $row['boton'] === null ? null : (string) $row['boton'],
                'mountedAt' => (string) $row['fecha_colocacion'],
                'mountedKm' => (int) $row['km_colocacion'],
            ];
        }

        return $placements;
    }

    public function available(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $mountable = array_values(array_map(
            static fn (NeumaticStatus $status): string => $status->value,
            array_filter(NeumaticStatus::cases(), static fn (NeumaticStatus $status): bool => $status->canBeMounted()),
        ));

        $query = $this->database->table('neumaticos n')
            ->select('n.id, n.numero, n.estado, n.sucursal_id, s.nombre AS branch_name')
            ->join('sucursales s', 's.id = n.sucursal_id AND s.empresa_id = n.empresa_id', 'inner')
            ->join('neumatico_colocaciones c', 'c.neumatico_id = n.id AND c.empresa_id = n.empresa_id AND c.activa = 1', 'left')
            ->where('n.empresa_id', $companyId)
            ->whereIn('n.estado', $mountable)
            ->where('c.id', null)
            ->orderBy('n.numero', 'ASC')
            ->orderBy('n.id', 'ASC');
        if ($branchIds !== null) {
            $query->whereIn('n.sucursal_id', $branchIds);
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'number' => (string) $row['numero'],
            'status' => (string) $row['estado'],
            'branchId' => (int) $row['sucursal_id'],
            'branchName' => (string) $row['branch_name'],
        ], $query->get()->getResultArray());
    }
}
