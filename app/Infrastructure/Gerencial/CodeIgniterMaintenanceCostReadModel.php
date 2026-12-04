<?php

declare(strict_types=1);

namespace App\Infrastructure\Gerencial;

use App\Application\Gerencial\Port\MaintenanceCostReadModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Adaptador de solo lectura para el cruce Gerencial → OT.
 *
 * Toma las órdenes FINALIZADAS por fecha de finalización, con el scope de
 * empresa/sucursal que resolvió el caso de uso. Las anuladas y abiertas quedan
 * fuera. Gomería se excluye explícitamente: los neumáticos son un rubro
 * separado y no se suman a este resultado.
 */
final class CodeIgniterMaintenanceCostReadModel implements MaintenanceCostReadModel
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function orders(
        int $companyId,
        ?array $branchIds,
        string $from,
        string $to,
        ?array $equipmentIds = null,
        ?int $branchId = null,
        ?int $equipmentId = null,
    ): array {
        if ($branchIds === [] || $equipmentIds === []) {
            return [];
        }

        $builder = $this->db->table('ordenes_trabajo o')
            ->select('o.id, o.numero, o.equipo_id, o.sucursal_id, o.origen, o.fecha_finalizacion, o.costo_mano_obra, o.costo_repuestos, o.otros_costos, o.costo_total, o.moneda_original, o.importe_original, o.tipo_cambio_ars, o.fecha_tipo_cambio, o.origen_tipo_cambio, o.importe_ars, e.patente, e.codigo')
            ->join('equipos e', 'e.id = o.equipo_id AND e.empresa_id = o.empresa_id', 'inner')
            ->where('o.empresa_id', $companyId)
            ->where('o.estado', 'FINALIZADA')
            ->where('o.fecha_finalizacion >=', $from . ' 00:00:00')
            ->where('o.fecha_finalizacion <=', $to . ' 23:59:59')
            ->where('o.origen !=', 'GOMERIA');

        if ($branchIds !== null) {
            $builder->whereIn('o.sucursal_id', $branchIds);
        }
        if ($branchId !== null) {
            $builder->where('o.sucursal_id', $branchId);
        }
        if ($equipmentId !== null) {
            $builder->where('o.equipo_id', $equipmentId);
        }
        if ($equipmentIds !== null) {
            $builder->whereIn('o.equipo_id', $equipmentIds);
        }

        $rows = $builder
            ->orderBy('o.fecha_finalizacion', 'ASC')
            ->orderBy('o.id', 'ASC')
            ->get()->getResultArray();

        return array_map(static function (array $row): array {
            $label = trim((string) ($row['patente'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($row['codigo'] ?? ''));
            }

            $row['equipo_label'] = $label !== '' ? $label : 'Equipo #' . (int) $row['equipo_id'];

            return $row;
        }, $rows);
    }
}
