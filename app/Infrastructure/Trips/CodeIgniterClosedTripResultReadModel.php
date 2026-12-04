<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\ClosedTripResultFilters;
use App\Application\Trips\Port\ClosedTripResultReadModel;
use App\Domain\Trips\Trip;
use CodeIgniter\Database\BaseConnection;

/**
 * Lectura de los viajes operativos cerrados para el resultado gerencial.
 *
 * No calcula margen ni comisión: devuelve fletes, costos, asignaciones y
 * haberes crudos. La regla vive en TripCompanyResult y se aplica una sola vez
 * en el caso de uso, igual que en la ficha del viaje.
 */
final class CodeIgniterClosedTripResultReadModel implements ClosedTripResultReadModel
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function trips(int $companyId, ?array $branchIds, ClosedTripResultFilters $filters): array
    {
        if ($branchIds === []) {
            return [];
        }

        $builder = $this->db->table('viajes_operativos v')
            ->select('v.id, v.numero, v.sucursal_id, v.fecha_salida_real, v.fecha_regreso_real, v.km_salida, v.km_regreso')
            ->where('v.empresa_id', $companyId)
            ->where('v.estado', Trip::FINALIZADO)
            ->where('v.fecha_regreso_real >=', $filters->from . ' 00:00:00')
            ->where('v.fecha_regreso_real <=', $filters->to . ' 23:59:59');
        if ($branchIds !== null) {
            $builder->whereIn('v.sucursal_id', $branchIds);
        }
        if ($filters->branchId !== null) {
            $builder->where('v.sucursal_id', $filters->branchId);
        }
        if ($filters->equipmentId !== null) {
            $builder->whereIn('v.id', $this->db->table('viaje_operativo_asignaciones')
                ->select('viaje_id')
                ->where('empresa_id', $companyId)
                ->where('rol', 'TRACTOR')
                ->where('equipo_id', $filters->equipmentId));
        }
        if ($filters->driverId !== null) {
            $builder->whereIn('v.id', $this->db->table('viaje_operativo_asignaciones')
                ->select('viaje_id')
                ->where('empresa_id', $companyId)
                ->where('rol', 'CHOFER')
                ->where('empleado_id', $filters->driverId));
        }
        if ($filters->customerId !== null) {
            $builder->whereIn('v.id', $this->db->table('viaje_operativo_tramos')
                ->select('viaje_id')
                ->where('empresa_id', $companyId)
                ->where('cliente_id', $filters->customerId)
                ->where('anulado_at', null));
        }
        $rows = $builder
            ->orderBy('v.fecha_regreso_real', 'DESC')
            ->orderBy('v.id', 'DESC')
            ->get()->getResultArray();
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $branches = $this->branchNames($companyId, array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['sucursal_id'],
            $rows,
        ))));
        $assignments = $this->assignments($companyId, $ids);
        $masterPercentages = $this->masterPercentages($companyId, $assignments);
        $legs = $this->legs($companyId, $ids);
        $fuel = $this->fuel($companyId, $ids);
        $expenses = $this->expenses($companyId, $ids);
        $otherEarnings = $this->otherEarnings($companyId, $ids);
        $companyDefault = DriverLiquidationDefault::read($this->db, $companyId);

        $result = [];
        foreach ($rows as $row) {
            $tripId = (int) $row['id'];
            $tripDate = substr((string) ($row['fecha_salida_real'] ?? $row['fecha_regreso_real'] ?? ''), 0, 10);
            $tripAssignments = $assignments[$tripId] ?? [];
            $drivers = [];
            $tractor = null;
            $tractorId = null;
            foreach ($tripAssignments as $assignment) {
                if ($assignment['rol'] === 'TRACTOR' && $tractor === null) {
                    $tractor = $assignment['equipo'];
                    $tractorId = $assignment['equipo_id'];
                }
                if ($assignment['rol'] !== 'CHOFER' || $assignment['empleado_id'] === null) {
                    continue;
                }
                $drivers[] = [
                    'empleado_id' => $assignment['empleado_id'],
                    'label' => $assignment['label'],
                    'porcentaje_liquidacion' => $assignment['porcentaje_liquidacion'],
                    'master_percentage' => $this->masterAt(
                        $masterPercentages[$assignment['empleado_id']] ?? [],
                        $tripDate,
                    ),
                ];
            }

            $result[] = [
                'id' => $tripId,
                'numero' => (int) $row['numero'],
                'sucursal_id' => (int) $row['sucursal_id'],
                'sucursal' => $branches[(int) $row['sucursal_id']] ?? null,
                'fecha_salida' => $row['fecha_salida_real'],
                'fecha_regreso' => (string) $row['fecha_regreso_real'],
                'km_salida' => $row['km_salida'] === null ? null : (int) $row['km_salida'],
                'km_regreso' => $row['km_regreso'] === null ? null : (int) $row['km_regreso'],
                'tractor' => $tractor,
                'tractor_id' => $tractorId,
                'drivers' => $drivers,
                'company_default_percentage' => $companyDefault,
                'legs' => $legs[$tripId] ?? [],
                'fuel_ars' => $fuel[$tripId]['importe_ars'] ?? 0.0,
                'fuel_liters' => $fuel[$tripId]['litros'] ?? 0.0,
                'fuel_without_price' => $fuel[$tripId]['sin_precio'] ?? 0,
                'expenses_ars' => $expenses[$tripId] ?? 0.0,
                'other_earnings' => $otherEarnings[$tripId] ?? [],
            ];
        }

        return $result;
    }

    public function options(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return ['branches' => [], 'equipment' => [], 'drivers' => [], 'customers' => []];
        }

        $branches = $this->db->table('sucursales')
            ->select('id, codigo code, nombre name')
            ->where('empresa_id', $companyId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->orderBy('nombre', 'ASC');
        if ($branchIds !== null) {
            $branches->whereIn('id', $branchIds);
        }

        $equipment = $this->db->table('viaje_operativo_asignaciones a')
            ->distinct()
            ->select('e.id, e.patente, e.codigo')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id')
            ->join('viajes_operativos v', 'v.id = a.viaje_id AND v.empresa_id = a.empresa_id')
            ->where('a.empresa_id', $companyId)
            ->where('a.rol', 'TRACTOR')
            ->where('v.estado', Trip::FINALIZADO);
        $drivers = $this->db->table('viaje_operativo_asignaciones a')
            ->distinct()
            ->select('emp.id, emp.nombre, emp.apellido')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id')
            ->join('viajes_operativos v', 'v.id = a.viaje_id AND v.empresa_id = a.empresa_id')
            ->where('a.empresa_id', $companyId)
            ->where('a.rol', 'CHOFER')
            ->where('v.estado', Trip::FINALIZADO);
        $customers = $this->db->table('viaje_operativo_tramos t')
            ->distinct()
            ->select('c.id, c.nombre')
            ->join('clientes c', 'c.id = t.cliente_id AND c.empresa_id = t.empresa_id')
            ->join('viajes_operativos v', 'v.id = t.viaje_id AND v.empresa_id = t.empresa_id')
            ->where('t.empresa_id', $companyId)
            ->where('t.anulado_at', null)
            ->where('v.estado', Trip::FINALIZADO);
        if ($branchIds !== null) {
            $equipment->whereIn('v.sucursal_id', $branchIds);
            $drivers->whereIn('v.sucursal_id', $branchIds);
            $customers->whereIn('v.sucursal_id', $branchIds);
        }

        return [
            'branches' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
            ], $branches->get()->getResultArray()),
            'equipment' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => trim((string) ($row['patente'] ?? '')) !== '' ? (string) $row['patente'] : (string) ($row['codigo'] ?? 'Equipo'),
                'hint' => trim((string) ($row['codigo'] ?? '')),
            ], $equipment->orderBy('e.patente', 'ASC')->get()->getResultArray()),
            'drivers' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => trim((string) $row['nombre'] . ' ' . (string) ($row['apellido'] ?? '')),
            ], $drivers->orderBy('emp.apellido', 'ASC')->orderBy('emp.nombre', 'ASC')->get()->getResultArray()),
            'customers' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['nombre'],
            ], $customers->orderBy('c.nombre', 'ASC')->get()->getResultArray()),
        ];
    }

    /**
     * @param list<int> $branchIds
     * @return array<int,string>
     */
    private function branchNames(int $companyId, array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $rows = $this->db->table('sucursales')
            ->select('id, nombre')
            ->where('empresa_id', $companyId)
            ->whereIn('id', $branchIds)
            ->get()->getResultArray();
        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['id']] = (string) $row['nombre'];
        }

        return $names;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array{rol:string,equipo:?string,empleado_id:?int,label:string,porcentaje_liquidacion:?float}>>
     */
    private function assignments(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_asignaciones a')
            ->select('a.viaje_id, a.rol, a.equipo_id, a.empleado_id, a.porcentaje_liquidacion, e.patente, e.codigo, emp.nombre, emp.apellido')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'left')
            ->where('a.empresa_id', $companyId)
            ->whereIn('a.viaje_id', $ids)
            ->orderBy('a.id', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $isDriver = (string) $row['rol'] === 'CHOFER';
            $grouped[(int) $row['viaje_id']][] = [
                'rol' => (string) $row['rol'],
                'equipo_id' => $row['equipo_id'] === null ? null : (int) $row['equipo_id'],
                'equipo' => trim((string) ($row['patente'] ?? '')) !== ''
                    ? (string) $row['patente']
                    : (trim((string) ($row['codigo'] ?? '')) ?: null),
                'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
                'label' => $isDriver
                    ? trim((string) $row['nombre'] . ' ' . (string) ($row['apellido'] ?? ''))
                    : '',
                'porcentaje_liquidacion' => $row['porcentaje_liquidacion'] === null
                    ? null
                    : (float) $row['porcentaje_liquidacion'],
            ];
        }

        return $grouped;
    }

    /**
     * Porcentaje del maestro vigente a la fecha de cada viaje, indexado por
     * empleado. Se lee una sola vez para todos los viajes del período.
     *
     * @param array<int,list<array{rol:string,empleado_id:?int}>> $assignments
     * @return array<int,list<array{desde:string,hasta:?string,porcentaje:float}>>
     */
    private function masterPercentages(int $companyId, array $assignments): array
    {
        $driverIds = [];
        foreach ($assignments as $tripAssignments) {
            foreach ($tripAssignments as $assignment) {
                if ($assignment['rol'] === 'CHOFER' && $assignment['empleado_id'] !== null) {
                    $driverIds[$assignment['empleado_id']] = true;
                }
            }
        }
        if ($driverIds === []) {
            return [];
        }

        $rows = $this->db->table('viajes_porcentajes_liquidacion_chofer')
            ->select('empleado_id, porcentaje, vigente_desde, vigente_hasta')
            ->where('empresa_id', $companyId)
            ->whereIn('empleado_id', array_keys($driverIds))
            ->where('activo', 1)
            ->orderBy('empleado_id', 'ASC')
            ->orderBy('vigente_desde', 'DESC')
            ->get()->getResultArray();

        $byDriver = [];
        foreach ($rows as $row) {
            $byDriver[(int) $row['empleado_id']][] = [
                'desde' => substr((string) $row['vigente_desde'], 0, 10),
                'hasta' => $row['vigente_hasta'] === null ? null : substr((string) $row['vigente_hasta'], 0, 10),
                'porcentaje' => (float) $row['porcentaje'],
            ];
        }

        return $byDriver;
    }

    /**
     * @param list<array{desde:string,hasta:?string,porcentaje:float}> $rows
     */
    private function masterAt(array $rows, string $date): ?float
    {
        if ($date === '') {
            return null;
        }
        foreach ($rows as $row) {
            if ($row['desde'] <= $date && ($row['hasta'] === null || $row['hasta'] >= $date)) {
                return $row['porcentaje'];
            }
        }

        return null;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    private function legs(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_tramos t')
            ->select('t.viaje_id, t.orden, t.cliente_id, t.origen, t.destino, t.toneladas, t.flete_facturacion_ars, t.flete_liquidacion_ars, c.nombre AS cliente')
            ->join('clientes c', 'c.id = t.cliente_id AND c.empresa_id = t.empresa_id', 'left')
            ->where('t.empresa_id', $companyId)
            ->whereIn('t.viaje_id', $ids)
            ->where('t.anulado_at', null)
            ->orderBy('t.viaje_id', 'ASC')
            ->orderBy('t.orden', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['viaje_id']][] = [
                'cliente_id' => $row['cliente_id'] === null ? null : (int) $row['cliente_id'],
                'cliente' => $row['cliente'] === null ? null : (string) $row['cliente'],
                'origen' => (string) $row['origen'],
                'destino' => (string) $row['destino'],
                'toneladas' => $row['toneladas'] === null ? null : (float) $row['toneladas'],
                'flete_facturacion_ars' => $row['flete_facturacion_ars'] === null ? null : (float) $row['flete_facturacion_ars'],
                'flete_liquidacion_ars' => $row['flete_liquidacion_ars'] === null ? null : (float) $row['flete_liquidacion_ars'],
            ];
        }

        return $grouped;
    }

    /**
     * @param list<int> $ids
     * @return array<int,array{importe_ars:float,litros:float,sin_precio:int}>
     */
    private function fuel(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_combustible')
            ->select('viaje_id, COALESCE(SUM(importe_ars), 0) AS importe_ars, COALESCE(SUM(litros), 0) AS litros, COUNT(CASE WHEN importe_ars IS NULL THEN 1 END) AS sin_precio', false)
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $ids)
            ->where('deleted_at', null)
            ->groupBy('viaje_id')
            ->get()->getResultArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['viaje_id']] = [
                'importe_ars' => (float) $row['importe_ars'],
                'litros' => (float) $row['litros'],
                'sin_precio' => (int) $row['sin_precio'],
            ];
        }

        return $result;
    }

    /**
     * @param list<int> $ids
     * @return array<int,float>
     */
    private function expenses(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_gastos')
            ->select('viaje_id, COALESCE(SUM(importe_ars), 0) AS importe_ars', false)
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $ids)
            ->where('deleted_at', null)
            ->groupBy('viaje_id')
            ->get()->getResultArray();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['viaje_id']] = (float) $row['importe_ars'];
        }

        return $result;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array{empleado_id:?int,importe_ars:float}>>
     */
    private function otherEarnings(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_otros_haberes')
            ->select('viaje_id, empleado_id, importe_ars')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $ids)
            ->where('deleted_at', null)
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['viaje_id']][] = [
                'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
                'importe_ars' => (float) $row['importe_ars'],
            ];
        }

        return $grouped;
    }
}
