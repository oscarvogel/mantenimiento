<?php

declare(strict_types=1);

namespace App\Infrastructure\Dashboard;

use App\Application\Dashboard\Port\DashboardLatestReadings;
use App\Application\Identity\ActorContext;
use CodeIgniter\Database\BaseConnection;

final readonly class CodeIgniterDashboardLatestReadings implements DashboardLatestReadings
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function byEquipment(ActorContext $actor): array
    {
        $companyId = $actor->companyId();
        if ($companyId === null) {
            return [];
        }

        $builder = $this->database->table('lecturas_equipo le')
            ->select(
                'le.equipo_id, '
                . 'MAX(CASE WHEN le.kilometraje IS NOT NULL THEN le.fecha_lectura END) AS km_fecha, '
                . 'MAX(CASE WHEN le.horometro IS NOT NULL THEN le.fecha_lectura END) AS horas_fecha',
                false,
            )
            ->join('equipos e', 'e.id = le.equipo_id AND e.empresa_id = le.empresa_id', 'inner')
            ->where('le.empresa_id', $companyId)
            ->where('e.deleted_at', null)
            ->where('le.anulada', 0)
            ->groupBy('le.equipo_id');

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds !== null) {
            if ($branchIds === []) {
                return [];
            }

            $builder->whereIn('e.sucursal_id', $branchIds);
        }

        $latest = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $latest[(int) $row['equipo_id']] = [
                'km' => ($row['km_fecha'] ?? null) === null ? null : (string) $row['km_fecha'],
                'horas' => ($row['horas_fecha'] ?? null) === null ? null : (string) $row['horas_fecha'],
            ];
        }

        return $latest;
    }
}
