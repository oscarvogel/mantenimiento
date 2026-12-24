<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\Port\DriverAccountReadModel;
use CodeIgniter\Database\BaseConnection;

/**
 * Lectura por lotes de la cuenta corriente del chofer.
 *
 * Hace una cantidad fija de consultas sin importar cuántos viajes entren en el
 * alcance: viajes, asignaciones, porcentajes del maestro, gastos, caja,
 * haberes, pagos activos, empleados y porcentaje por defecto de la empresa.
 * No consulta telemetría ni llama a GetOperationalTrip por cada viaje.
 */
final class CodeIgniterDriverAccountReadModel implements DriverAccountReadModel
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function load(int $companyId, ?array $branchIds): array
    {
        $companyDefault = DriverLiquidationDefault::read($this->database, $companyId);
        if ($branchIds === []) {
            return [
                'company_default_percentage' => $companyDefault,
                'drivers' => [],
                'trips' => [],
            ];
        }

        $tripRows = $this->tripsInScope($companyId, $branchIds);
        if ($tripRows === []) {
            return [
                'company_default_percentage' => $companyDefault,
                'drivers' => [],
                'trips' => [],
            ];
        }
        $tripIds = array_map(static fn (array $row): int => (int) $row['id'], $tripRows);
        $tripDates = [];
        foreach ($tripRows as $row) {
            $tripDates[(int) $row['id']] = $this->tripDate($row);
        }

        $assignments = $this->assignments($companyId, $tripIds);
        $driverIds = [];
        foreach ($assignments as $assignment) {
            if ($assignment['empleado_id'] !== null) {
                $driverIds[$assignment['empleado_id']] = true;
            }
        }

        $payments = $this->activePayments($companyId, $tripIds);
        foreach ($payments as $payment) {
            if ($payment['empleado_id'] > 0) {
                $driverIds[$payment['empleado_id']] = true;
            }
        }
        $driverIdsList = array_keys($driverIds);
        sort($driverIdsList);

        $masterPercentageRows = $this->masterPercentageRows($companyId, $driverIdsList);
        foreach ($assignments as &$assignment) {
            $assignment['master_percentage'] = $this->masterPercentageFor(
                $assignment['empleado_id'],
                $tripDates[(int) $assignment['viaje_id']] ?? '',
                $masterPercentageRows,
            );
        }
        unset($assignment);

        $employees = $this->employees($companyId, $driverIdsList);
        $drivers = array_values($employees);
        $labels = [];
        foreach ($employees as $employeeId => $employee) {
            $labels[$employeeId] = trim((string) $employee['nombre'] . ' ' . (string) $employee['apellido']);
        }

        $tripsById = [];
        foreach ($tripRows as $row) {
            $id = (int) $row['id'];
            $tripsById[$id] = [
                'id' => $id,
                'numero' => (int) $row['numero'],
                'sucursal_id' => (int) $row['sucursal_id'],
                'estado' => (string) $row['estado'],
                'fecha_salida_planificada' => $row['fecha_salida_planificada'],
                'fecha_salida_real' => $row['fecha_salida_real'],
                'fecha_regreso_planificada' => $row['fecha_regreso_planificada'],
                'fecha_regreso_real' => $row['fecha_regreso_real'],
                'drivers' => [],
                'legs' => [],
                'expenses' => [],
                'cash_movements' => [],
                'other_earnings' => [],
                'payment' => null,
            ];
        }

        foreach ($assignments as $assignment) {
            $tripId = (int) $assignment['viaje_id'];
            if (! isset($tripsById[$tripId])) {
                continue;
            }
            $employeeId = $assignment['empleado_id'];
            $tripsById[$tripId]['drivers'][] = [
                'empleado_id' => $employeeId,
                'porcentaje_liquidacion' => $assignment['porcentaje_liquidacion'],
                'master_percentage' => $assignment['master_percentage'],
                'label' => $employeeId === null ? null : ($labels[$employeeId] ?? null),
                'desde' => $assignment['desde'],
                'hasta' => $assignment['hasta'],
            ];
        }

        foreach ($this->legs($companyId, $tripIds) as $leg) {
            $tripId = (int) $leg['viaje_id'];
            if (isset($tripsById[$tripId])) {
                $tripsById[$tripId]['legs'][] = [
                    'id' => (int) $leg['id'],
                    'orden' => (int) $leg['orden'],
                    'origen' => (string) $leg['origen'],
                    'destino' => (string) $leg['destino'],
                    'flete_liquidacion_ars' => $leg['flete_liquidacion_ars'] === null
                        ? null
                        : (float) $leg['flete_liquidacion_ars'],
                ];
            }
        }
        foreach ($this->expenses($companyId, $tripIds) as $expense) {
            $tripId = (int) $expense['viaje_id'];
            if (isset($tripsById[$tripId])) {
                $tripsById[$tripId]['expenses'][] = [
                    'importe_ars' => (float) ($expense['importe_ars'] ?? 0),
                    'pagado_por' => $expense['pagado_por'] === null ? null : (string) $expense['pagado_por'],
                    'pagado_de_caja' => (int) ($expense['pagado_de_caja'] ?? 0) === 1,
                ];
            }
        }
        foreach ($this->cashMovements($companyId, $tripIds) as $movement) {
            $tripId = (int) $movement['viaje_id'];
            if (isset($tripsById[$tripId])) {
                $tripsById[$tripId]['cash_movements'][] = [
                    'tipo' => (string) $movement['tipo'],
                    'importe_ars' => (float) ($movement['importe_ars'] ?? 0),
                    'fecha' => $movement['fecha'],
                ];
            }
        }
        foreach ($this->otherEarnings($companyId, $tripIds) as $earning) {
            $tripId = (int) $earning['viaje_id'];
            if (isset($tripsById[$tripId])) {
                $tripsById[$tripId]['other_earnings'][] = [
                    'empleado_id' => (int) $earning['empleado_id'],
                    'importe_ars' => (float) ($earning['importe_ars'] ?? 0),
                ];
            }
        }
        foreach ($payments as $tripId => $payment) {
            if (isset($tripsById[$tripId])) {
                $tripsById[$tripId]['payment'] = $payment;
            }
        }

        return [
            'company_default_percentage' => $companyDefault,
            'drivers' => $drivers,
            'trips' => array_values($tripsById),
        ];
    }

    /** @param list<int>|null $branchIds @return list<array<string,mixed>> */
    private function tripsInScope(int $companyId, ?array $branchIds): array
    {
        $assignmentsTable = $this->table('viaje_operativo_asignaciones');
        $paymentsTable = $this->table('viaje_operativo_liquidaciones');
        $builder = $this->database->table('viajes_operativos v')
            ->select('v.id, v.numero, v.sucursal_id, v.estado, v.fecha_salida_planificada, v.fecha_salida_real, v.fecha_regreso_planificada, v.fecha_regreso_real')
            ->where('v.empresa_id', $companyId)
            ->where(
                '(EXISTS (SELECT 1 FROM ' . $assignmentsTable . " a WHERE a.empresa_id = v.empresa_id AND a.viaje_id = v.id AND a.rol = 'CHOFER')"
                . ' OR EXISTS (SELECT 1 FROM ' . $paymentsTable . ' l WHERE l.empresa_id = v.empresa_id AND l.viaje_id = v.id AND l.anulado_at IS NULL))',
                null,
                false,
            )
            ->orderBy('v.id', 'ASC');
        if ($branchIds !== null) {
            $builder->whereIn('v.sucursal_id', $branchIds);
        }

        return $builder->get()->getResultArray();
    }

    /**
     * IDs de empleados, entre los indicados, con cuenta corriente de chofer en
     * el alcance. Una sola consulta acotada: no carga cuentas ni viajes.
     *
     * @param list<int>|null $branchIds
     * @param list<int> $employeeIds
     * @return list<int>
     */
    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array
    {
        $employeeIds = array_values(array_unique(array_filter(
            array_map('intval', $employeeIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($employeeIds === [] || $branchIds === []) {
            return [];
        }
        if ($branchIds !== null) {
            $branchIds = array_values(array_unique(array_filter(
                array_map('intval', $branchIds),
                static fn (int $id): bool => $id > 0,
            )));
            if ($branchIds === []) {
                return [];
            }
        }

        $assignments = $this->table('viaje_operativo_asignaciones');
        $payments = $this->table('viaje_operativo_liquidaciones');
        $trips = $this->table('viajes_operativos');
        $employees = $this->table('empleados');
        $employeePlaceholders = implode(', ', array_fill(0, count($employeeIds), '?'));
        $branchFilter = '';
        $branchBinds = [];
        if ($branchIds !== null) {
            $branchFilter = ' AND v.sucursal_id IN (' . implode(', ', array_fill(0, count($branchIds), '?')) . ')';
            $branchBinds = $branchIds;
        }
        $sql = 'SELECT DISTINCT ids.empleado_id FROM ('
            . 'SELECT a.empleado_id AS empleado_id FROM ' . $assignments . ' a '
            . 'INNER JOIN ' . $trips . ' v ON v.id = a.viaje_id AND v.empresa_id = a.empresa_id '
            . 'INNER JOIN ' . $employees . ' e ON e.id = a.empleado_id AND e.empresa_id = a.empresa_id '
            . "WHERE a.empresa_id = ? AND a.rol = 'CHOFER' AND a.empleado_id IN (" . $employeePlaceholders . ')' . $branchFilter
            . ' UNION '
            . 'SELECT l.empleado_id AS empleado_id FROM ' . $payments . ' l '
            . 'INNER JOIN ' . $trips . ' v ON v.id = l.viaje_id AND v.empresa_id = l.empresa_id '
            . 'INNER JOIN ' . $employees . ' e ON e.id = l.empleado_id AND e.empresa_id = l.empresa_id '
            . 'WHERE l.empresa_id = ? AND l.anulado_at IS NULL AND l.empleado_id IN (' . $employeePlaceholders . ')' . $branchFilter
            . ') ids ORDER BY ids.empleado_id ASC';
        $binds = array_merge(
            [$companyId],
            $employeeIds,
            $branchBinds,
            [$companyId],
            $employeeIds,
            $branchBinds,
        );
        $rows = $this->database->query($sql, $binds)->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['empleado_id'], $rows);
    }

    /**
     * Hijas de viajes ya acotados por empresa y sucursal: no se vuelve a
     * filtrar por `sucursal_id` en la tabla hija.
     *
     * @param list<int> $tripIds
     * @return list<array<string,mixed>>
     */
    private function assignments(int $companyId, array $tripIds): array
    {
        $rows = $this->database->table('viaje_operativo_asignaciones a')
            ->select('a.id, a.viaje_id, a.empleado_id, a.porcentaje_liquidacion, a.desde, a.hasta')
            ->where('a.empresa_id', $companyId)
            ->where('a.rol', 'CHOFER')
            ->whereIn('a.viaje_id', $tripIds)
            ->orderBy('a.id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'viaje_id' => (int) $row['viaje_id'],
            'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
            'porcentaje_liquidacion' => $row['porcentaje_liquidacion'] === null ? null : (float) $row['porcentaje_liquidacion'],
            'desde' => $row['desde'],
            'hasta' => $row['hasta'],
        ], $rows);
    }

    /**
     * Filas activas del maestro de porcentajes por chofer, ordenadas por
     * vigencia descendente. La resolución por fecha de viaje se hace en PHP
     * para mantener la misma regla que `masterPercentagesForDrivers` con una
     * sola consulta por lote.
     *
     * @param list<int> $driverIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function masterPercentageRows(int $companyId, array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }
        $rows = $this->database->table('viajes_porcentajes_liquidacion_chofer')
            ->select('empleado_id, porcentaje, vigente_desde, vigente_hasta')
            ->where('empresa_id', $companyId)
            ->whereIn('empleado_id', $driverIds)
            ->where('activo', 1)
            ->orderBy('empleado_id', 'ASC')
            ->orderBy('vigente_desde', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()->getResultArray();

        $byEmployee = [];
        foreach ($rows as $row) {
            $byEmployee[(int) $row['empleado_id']][] = $row;
        }

        return $byEmployee;
    }

    /** @param array<int,list<array<string,mixed>>> $rowsByEmployee */
    private function masterPercentageFor(?int $employeeId, string $date, array $rowsByEmployee): ?float
    {
        if ($employeeId === null || $date === '') {
            return null;
        }
        foreach ($rowsByEmployee[$employeeId] ?? [] as $row) {
            $from = substr((string) $row['vigente_desde'], 0, 10);
            $until = $row['vigente_hasta'] === null ? null : substr((string) $row['vigente_hasta'], 0, 10);
            if ($from <= $date && ($until === null || $until === '' || $until >= $date)) {
                return (float) $row['porcentaje'];
            }
        }

        return null;
    }

    /** @param list<int> $driverIds @return array<int,array<string,mixed>> */
    private function employees(int $companyId, array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }
        $rows = $this->database->table('empleados')
            ->select('id, nombre, apellido, documento, legajo, activo, fecha_baja, deleted_at')
            ->where('empresa_id', $companyId)
            ->whereIn('id', $driverIds)
            ->orderBy('apellido', 'ASC')
            ->orderBy('nombre', 'ASC')
            ->get()->getResultArray();

        $employees = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $active = (int) ($row['activo'] ?? 1) === 1;
            $terminated = $row['fecha_baja'] !== null && trim((string) $row['fecha_baja']) !== '';
            $deleted = $row['deleted_at'] !== null && trim((string) $row['deleted_at']) !== '';
            $employees[$id] = [
                'id' => $id,
                'nombre' => (string) $row['nombre'],
                'apellido' => (string) ($row['apellido'] ?? ''),
                'documento' => $row['documento'],
                'legajo' => $row['legajo'],
                'activo' => $active,
                'dado_de_baja' => ! $active || $terminated || $deleted,
                'fecha_baja' => $terminated ? (string) $row['fecha_baja'] : null,
            ];
        }

        return $employees;
    }

    /**
     * @param list<int> $tripIds
     * @return list<array<string,mixed>>
     */
    private function legs(int $companyId, array $tripIds): array
    {
        return $this->database->table('viaje_operativo_tramos')
            ->select('id, viaje_id, orden, origen, destino, flete_liquidacion_ars')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $tripIds)
            ->where('anulado_at', null)
            ->orderBy('viaje_id', 'ASC')
            ->orderBy('orden', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * @param list<int> $tripIds
     * @return list<array<string,mixed>>
     */
    private function expenses(int $companyId, array $tripIds): array
    {
        return $this->database->table('viaje_operativo_gastos')
            ->select('viaje_id, importe_ars, pagado_por, pagado_de_caja')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $tripIds)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * @param list<int> $tripIds
     * @return list<array<string,mixed>>
     */
    private function cashMovements(int $companyId, array $tripIds): array
    {
        return $this->database->table('viaje_operativo_caja_movimientos')
            ->select('viaje_id, tipo, importe_ars, fecha')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $tripIds)
            ->where('deleted_at', null)
            ->orderBy('fecha', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * @param list<int> $tripIds
     * @return list<array<string,mixed>>
     */
    private function otherEarnings(int $companyId, array $tripIds): array
    {
        return $this->database->table('viaje_operativo_otros_haberes')
            ->select('viaje_id, empleado_id, importe_ars')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $tripIds)
            ->where('deleted_at', null)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
    }

    /**
     * Pago activo por viaje. Un pago anulado no cuenta: el viaje vuelve a estar
     * pendiente.
     *
     * @param list<int> $tripIds
     * @return array<int,array<string,mixed>>
     */
    private function activePayments(int $companyId, array $tripIds): array
    {
        $rows = $this->database->table('viaje_operativo_liquidaciones l')
            ->select('l.id, l.viaje_id, l.empleado_id, l.fecha_pago, l.comision_ars, l.otros_haberes_ars, l.gastos_chofer_ars, l.anticipos_ars, l.caja_ars, l.total_ars, l.medio_pago_id, l.comprobante, l.observaciones, m.nombre AS medio_pago')
            ->join('viajes_medios_pago m', 'm.id = l.medio_pago_id AND m.empresa_id = l.empresa_id', 'left')
            ->where('l.empresa_id', $companyId)
            ->where('l.anulado_at', null)
            ->whereIn('l.viaje_id', $tripIds)
            ->orderBy('l.id', 'ASC')
            ->get()->getResultArray();

        $payments = [];
        foreach ($rows as $row) {
            $tripId = (int) $row['viaje_id'];
            if (isset($payments[$tripId])) {
                continue;
            }
            $payments[$tripId] = [
                'id' => (int) $row['id'],
                'viaje_id' => $tripId,
                'empleado_id' => (int) $row['empleado_id'],
                'fecha_pago' => $row['fecha_pago'],
                'comision_ars' => (float) ($row['comision_ars'] ?? 0),
                'otros_haberes_ars' => (float) ($row['otros_haberes_ars'] ?? 0),
                'gastos_chofer_ars' => (float) ($row['gastos_chofer_ars'] ?? 0),
                'anticipos_ars' => (float) ($row['anticipos_ars'] ?? 0),
                'caja_ars' => (float) ($row['caja_ars'] ?? 0),
                'total_ars' => (float) ($row['total_ars'] ?? 0),
                'medio_pago_id' => $row['medio_pago_id'] === null ? null : (int) $row['medio_pago_id'],
                'medio_pago' => $row['medio_pago'],
                'comprobante' => $row['comprobante'],
                'observaciones' => $row['observaciones'],
            ];
        }

        return $payments;
    }

    /** @param array<string,mixed> $trip */
    private function tripDate(array $trip): string
    {
        foreach (['fecha_salida_real', 'fecha_salida_planificada'] as $key) {
            $value = trim((string) ($trip[$key] ?? ''));
            if ($value !== '' && ! str_starts_with($value, '0000-00-00')) {
                return substr($value, 0, 10);
            }
        }

        return '';
    }

    private function table(string $name): string
    {
        return $this->database->prefixTable($name);
    }
}
