<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripFuelDestination;
use App\Domain\Trips\TripLegLiquidationBasis;
use CodeIgniter\Database\BaseConnection;

final class CodeIgniterOperationalTripReadModel implements OperationalTripReadModel
{
    private const STATUS_LABELS = [
        Trip::PLANIFICADO => 'Planificado',
        Trip::EN_CURSO => 'En curso',
        Trip::FINALIZADO => 'Finalizado',
        Trip::CANCELADO => 'Cancelado',
    ];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function branches(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $builder = $this->db->table('sucursales')
            ->select('id, codigo code, nombre name')
            ->where('empresa_id', $companyId)
            ->where('estado', 1)
            ->where('deleted_at', null)
            ->orderBy('nombre', 'ASC');
        if ($branchIds !== null) {
            $builder->whereIn('id', $branchIds);
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
        ], $builder->get()->getResultArray());
    }

    /**
     * Patentes del parque de la empresa para filtrar el listado.
     *
     * @param list<int>|null $branchIds
     * @return list<array{value:string,label:string,hint:string}>
     */
    public function equipmentOptions(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }

        $builder = $this->db->table('equipos')
            ->select('patente, codigo')
            ->where('empresa_id', $companyId)
            ->where('deleted_at', null)
            ->where('patente IS NOT NULL')
            ->where('patente <>', '')
            ->orderBy('patente', 'ASC');
        // No se filtra por `equipos.estado`: esa columna es VARCHAR ('ACTIVO' /
        // 'BAJA'), no un entero, y el filtro sirve para consultar la historia de
        // una patente: una unidad dada de baja conserva viajes consultables.
        // Lo único que se descarta es la baja lógica (`deleted_at`).
        // Tampoco se acota por sucursal: el listado de viajes ya está acotado,
        // y un equipo asignado puede tener su ficha en otra sucursal.

        $options = [];
        foreach ($builder->get()->getResultArray() as $row) {
            $plate = trim((string) ($row['patente'] ?? ''));
            if ($plate === '') {
                continue;
            }
            $options[] = [
                'value' => $plate,
                'label' => $plate,
                'hint' => trim((string) ($row['codigo'] ?? '')),
            ];
        }

        return $options;
    }

    /**
     * Choferes que aparecen en viajes del alcance, para filtrar el listado.
     *
     * @param list<int>|null $branchIds
     * @return list<array{id:int,label:string}>
     */
    public function driverOptions(int $companyId, ?array $branchIds): array
    {
        return OperationalTripDriverOptions::for($this->db, $companyId, $branchIds);
    }

    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array

    {
        if ($branchIds === []) {
            return ['items' => [], 'total' => 0];
        }

        $builder = $this->db->table('viajes_operativos v')
            ->select('v.*')
            ->where('v.empresa_id', $companyId);
        if ($branchIds !== null) {
            $builder->whereIn('v.sucursal_id', $branchIds);
        }
        if ($filters->branchId !== null) {
            $builder->where('v.sucursal_id', $filters->branchId);
        }
        if ($filters->status !== null) {
            if ($filters->status === OperationalTripFilters::PENDIENTE_CIERRE) {
                // Recorrido terminado y viaje sin cerrar: todos los tramos con
                // fecha de fin y al menos un tramo cargado.
                $builder->where('v.estado', Trip::EN_CURSO);
                $builder->whereIn('v.id', $this->db->table('viaje_operativo_tramos')
                    ->select('viaje_id')
                    ->where('empresa_id', $companyId)
                    ->where('anulado_at', null));
                $builder->whereNotIn('v.id', $this->db->table('viaje_operativo_tramos')
                    ->select('viaje_id')
                    ->where('empresa_id', $companyId)
                    ->where('anulado_at', null)
                    ->where('fecha_fin', null));
            } else {
                $builder->where('v.estado', $filters->status);
            }
        }
        if ($filters->settlement !== null) {
            // El pago de la liquidación es una dimensión aparte del estado del
            // viaje: solo tiene sentido sobre viajes finalizados.
            $paidTripIds = $this->db->table('viaje_operativo_liquidaciones')
                ->select('viaje_id')
                ->where('empresa_id', $companyId)
                ->where('anulado_at', null);
            if ($filters->settlement === OperationalTripFilters::LIQUIDACION_PAGADA) {
                $builder->whereIn('v.id', $paidTripIds);
            } else {
                $builder->where('v.estado', Trip::FINALIZADO);
                $builder->whereNotIn('v.id', $paidTripIds);
            }
        }
        if ($filters->plate !== null) {
            // La patente puede ser la del tractor o la de un semirremolque.
            $builder->whereIn('v.id', $this->db->table('viaje_operativo_asignaciones a')
                ->select('a.viaje_id')
                ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id')
                ->where('a.empresa_id', $companyId)
                ->where('LOWER(e.patente) LIKE', '%' . mb_strtolower($filters->plate) . '%'));
        }
        OperationalTripScopeConditions::apply($builder, $this->db, $companyId, $filters);
        if ($filters->from !== null) {
            $builder->where('v.fecha_salida_planificada >=', $filters->from . ' 00:00:00');
        }
        if ($filters->to !== null) {
            $builder->where('v.fecha_salida_planificada <=', $filters->to . ' 23:59:59');
        }
        if ($filters->search !== null) {
            $builder->groupStart()
                ->like('CAST(v.numero AS CHAR)', $filters->search)
                ->orLike('v.observaciones', $filters->search)
                ->groupEnd();
        }
        $direction = $filters->isAscending() ? 'ASC' : 'DESC';
        $builder->orderBy('COALESCE(v.fecha_salida_real, v.fecha_salida_planificada)', $direction, false);
        $builder->orderBy('v.id', $direction);

        $total = $builder->countAllResults(false);
        $rows = $builder->get($perPage, max(0, ($page - 1) * $perPage))->getResultArray();
        if ($rows === []) {
            return ['items' => [], 'total' => $total];
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $assignments = $this->assignmentsFor($companyId, $ids);
        $stops = $this->stopsFor($companyId, $ids);
        $legs = $this->legsFor($companyId, $ids);
        $payments = $this->settlementPaymentsFor($companyId, $ids);

        $items = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $tripAssignments = $assignments[$id] ?? [];
            $tripStops = $stops[$id] ?? [];
            $tripLegs = $legs[$id] ?? null;
            $items[] = [
                'id' => $id,
                'numero' => (int) $row['numero'],
                'estado' => (string) $row['estado'],
                'estado_label' => self::STATUS_LABELS[(string) $row['estado']] ?? (string) $row['estado'],
                'sucursal_id' => (int) $row['sucursal_id'],
                'fecha_salida_planificada' => $row['fecha_salida_planificada'],
                'fecha_regreso_planificada' => $row['fecha_regreso_planificada'],
                'fecha_salida_real' => $row['fecha_salida_real'],
                'km_salida' => $row['km_salida'] === null ? null : (int) $row['km_salida'],
                'tractor' => $this->roleLabel($tripAssignments, 'TRACTOR'),
                'acoplado' => $this->roleLabel($tripAssignments, 'ACOPLADO'),
                'acoplados' => $this->roleLabels($tripAssignments, 'ACOPLADO'),
                'choferes' => $this->roleLabels($tripAssignments, 'CHOFER'),
                // El recorrido comercial sale de los tramos, que son
                // obligatorios. Las paradas son el itinerario fino: solo
                // completan el recorrido si el viaje no tiene tramos.
                'origen' => $tripLegs['origen'] ?? ($tripStops[0]['ubicacion'] ?? null),
                'destino' => $tripLegs['destino'] ?? ($tripStops === [] ? null : $tripStops[count($tripStops) - 1]['ubicacion']),
                'paradas' => count($tripStops),
                'tramos' => $tripLegs === null ? 0 : $tripLegs['tramos'],
                'tramos_cerrados' => $tripLegs === null ? 0 : $tripLegs['tramos_cerrados'],
                'recorrido_cerrado' => $tripLegs !== null
                    && $tripLegs['tramos'] > 0
                    && $tripLegs['tramos_cerrados'] === $tripLegs['tramos'],
                'fecha_fin_ultimo' => $tripLegs['fecha_fin_ultimo'] ?? null,
                'liquidacion_pagada' => isset($payments[$id]),
                'liquidacion_pagada_at' => $payments[$id]['fecha_pago'] ?? null,
                'liquidacion_pagada_total_ars' => isset($payments[$id]) ? $payments[$id]['total_ars'] : null,
            ];
        }

        return ['items' => $items, 'total' => (int) $total];
    }

    /**
     * Recorrido comercial de cada viaje: primer tramo y ultimo tramo.
     *
     * @param list<int> $ids
     * @return array<int,array{origen:string,destino:string,tramos:int}>
     */
    private function legsFor(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_tramos')
            ->select('viaje_id, origen, destino, fecha_fin')
            ->where('empresa_id', $companyId)
            ->where('anulado_at', null)
            ->whereIn('viaje_id', $ids)
            ->orderBy('viaje_id', 'ASC')
            ->orderBy('orden', 'ASC')
            ->get()->getResultArray();

        $legs = [];
        foreach ($rows as $row) {
            $tripId = (int) $row['viaje_id'];
            if (! isset($legs[$tripId])) {
                $legs[$tripId] = [
                    'origen' => (string) $row['origen'],
                    'destino' => (string) $row['destino'],
                    'tramos' => 0,
                    'tramos_cerrados' => 0,
                    'fecha_fin_ultimo' => null,
                ];
            }
            $legs[$tripId]['destino'] = (string) $row['destino'];
            $legs[$tripId]['tramos']++;
            $endDate = $row['fecha_fin'] === null ? null : trim((string) $row['fecha_fin']);
            if ($endDate === null || $endDate === '' || $endDate === '0000-00-00' || $endDate === '0000-00-00 00:00:00') {
                continue;
            }
            $legs[$tripId]['tramos_cerrados']++;
            if ($legs[$tripId]['fecha_fin_ultimo'] === null || $endDate > $legs[$tripId]['fecha_fin_ultimo']) {
                $legs[$tripId]['fecha_fin_ultimo'] = $endDate;
            }
        }

        return $legs;
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        if ($branchIds === []) {
            return null;
        }

        $builder = $this->db->table('viajes_operativos v')
            ->select('v.*')
            ->where('v.empresa_id', $companyId)
            ->where('v.id', $tripId);
        if ($branchIds !== null) {
            $builder->whereIn('v.sucursal_id', $branchIds);
        }
        $row = $builder->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        $branchName = $this->db->table('sucursales')
            ->select('nombre')
            ->where('id', (int) $row['sucursal_id'])
            ->where('empresa_id', $companyId)
            ->get()->getRowArray();
        $company = $this->db->table('empresas')
            ->select('razon_social, nombre_fantasia')
            ->where('id', $companyId)
            ->get()->getRowArray();

        return [
            'company' => [
                'name' => trim((string) ($company['razon_social'] ?? '')) !== ''
                    ? (string) $company['razon_social']
                    : (string) ($company['nombre_fantasia'] ?? ''),
            ],
            // Respaldo para los choferes que no tienen fila en el maestro de
            // porcentajes de liquidacion.
            'company_default_percentage' => DriverLiquidationDefault::read($this->db, $companyId),
            'trip' => [
                'id' => (int) $row['id'],
                'numero' => (int) $row['numero'],
                'estado' => (string) $row['estado'],
                'estado_label' => self::STATUS_LABELS[(string) $row['estado']] ?? (string) $row['estado'],
                'sucursal_id' => (int) $row['sucursal_id'],
                'sucursal' => $branchName === null ? null : (string) $branchName['nombre'],
                'fecha_salida_planificada' => $row['fecha_salida_planificada'],
                'fecha_regreso_planificada' => $row['fecha_regreso_planificada'],
                'fecha_salida_real' => $row['fecha_salida_real'],
                'fecha_regreso_real' => $row['fecha_regreso_real'],
                'km_salida' => $row['km_salida'] === null ? null : (int) $row['km_salida'],
                'km_regreso' => $row['km_regreso'] === null ? null : (int) $row['km_regreso'],
                'observaciones' => $row['observaciones'],
                'motivo_cancelacion' => $row['motivo_cancelacion'],
                'created_at' => $row['created_at'],
            ],
            'assignments' => $this->assignmentDetails($companyId, $tripId),
            'legs' => $this->legDetails($companyId, $tripId),
            // Los tramos anulados se muestran aparte y no entran en ningún total.
            'cancelled_legs' => $this->cancelledLegDetails($companyId, $tripId),
            'stops' => $this->stopDetails($companyId, $tripId),
            'fuel' => $this->fuelDetails($companyId, $tripId),
            'expenses' => $this->expenseDetails($companyId, $tripId),
            'cashMovements' => $this->cashMovementDetails($companyId, $tripId),
            'otherEarnings' => $this->otherEarningDetails($companyId, $tripId),
            'logbook' => $this->logbookDetails($companyId, $tripId),
            'settlement_payment' => $this->settlementPayment($companyId, $tripId),
            'options' => $this->costOptions($companyId),
        ];
    }

    /**
     * Pago activo de la liquidación del chofer para el detalle del viaje.
     *
     * @return array<string,mixed>|null
     */
    private function settlementPayment(int $companyId, int $tripId): ?array
    {
        $row = $this->db->table('viaje_operativo_liquidaciones l')
            ->select('l.id, l.empleado_id, l.fecha_pago, l.comision_ars, l.otros_haberes_ars, l.gastos_chofer_ars, l.anticipos_ars, l.caja_ars, l.total_ars, l.medio_pago_id, l.comprobante, l.observaciones, l.pagado_por, l.created_at, u.nombre AS pagado_por_nombre, m.nombre AS medio_pago')
            ->join('usuarios u', 'u.id = l.pagado_por', 'left')
            ->join('viajes_medios_pago m', 'm.id = l.medio_pago_id AND m.empresa_id = l.empresa_id', 'left')
            ->where('l.empresa_id', $companyId)
            ->where('l.viaje_id', $tripId)
            ->where('l.anulado_at', null)
            ->get()->getRowArray();

        if ($row === null) {
            return null;
        }

        foreach (['comision_ars', 'otros_haberes_ars', 'gastos_chofer_ars', 'anticipos_ars', 'caja_ars', 'total_ars'] as $field) {
            $row[$field] = (float) ($row[$field] ?? 0);
        }
        foreach (['id', 'empleado_id', 'pagado_por'] as $field) {
            $row[$field] = (int) $row[$field];
        }
        $row['medio_pago_id'] = $row['medio_pago_id'] === null ? null : (int) $row['medio_pago_id'];

        return $row;
    }

    /**
     * Pagos activos de la liquidación para la página del listado.
     *
     * @param list<int> $ids
     * @return array<int,array{fecha_pago:string,total_ars:float}>
     */
    private function settlementPaymentsFor(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_liquidaciones')
            ->select('viaje_id, fecha_pago, total_ars')
            ->where('empresa_id', $companyId)
            ->where('anulado_at', null)
            ->whereIn('viaje_id', $ids)
            ->get()->getResultArray();

        $payments = [];
        foreach ($rows as $row) {
            $payments[(int) $row['viaje_id']] = [
                'fecha_pago' => (string) $row['fecha_pago'],
                'total_ars' => (float) $row['total_ars'],
            ];
        }

        return $payments;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    private function assignmentsFor(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_asignaciones a')
            ->select('a.viaje_id, a.rol, a.equipo_id, a.empleado_id, e.patente, e.codigo, emp.nombre, emp.apellido')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'left')
            ->where('a.empresa_id', $companyId)
            ->whereIn('a.viaje_id', $ids)
            ->orderBy('a.id', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['viaje_id']][] = $row;
        }

        return $grouped;
    }

    /**
     * @param list<int> $ids
     * @return array<int,list<array<string,mixed>>>
     */
    private function stopsFor(int $companyId, array $ids): array
    {
        $rows = $this->db->table('viaje_operativo_paradas')
            ->select('viaje_id, orden, tipo, ubicacion')
            ->where('empresa_id', $companyId)
            ->whereIn('viaje_id', $ids)
            ->orderBy('viaje_id', 'ASC')
            ->orderBy('orden', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['viaje_id']][] = $row;
        }

        return $grouped;
    }

    /** @return list<array<string,mixed>> */
    private function assignmentDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_asignaciones a')
            ->select('a.rol, a.desde, a.hasta, a.equipo_id, a.empleado_id, a.porcentaje_liquidacion, e.patente, e.codigo, e.km_actual, emp.nombre, emp.apellido')
            ->join('equipos e', 'e.id = a.equipo_id AND e.empresa_id = a.empresa_id', 'left')
            ->join('empleados emp', 'emp.id = a.empleado_id AND emp.empresa_id = a.empresa_id', 'left')
            ->where('a.empresa_id', $companyId)
            ->where('a.viaje_id', $tripId)
            ->orderBy('a.id', 'ASC')
            ->get()->getResultArray();

        $driverIds = array_values(array_filter(array_map(
            static fn (array $row): ?int => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
            $rows,
        )));
        $masterPercentages = $this->masterPercentagesForDrivers($companyId, $tripId, $driverIds);

        return array_map(function (array $row) use ($masterPercentages): array {
            $role = (string) $row['rol'];
            $label = $role === 'CHOFER'
                ? trim((string) $row['nombre'] . ' ' . (string) ($row['apellido'] ?? ''))
                : $this->equipmentLabel($row);

            return [
                'rol' => $role,
                'rol_label' => match ($role) {
                    'TRACTOR' => 'Tractor / camión',
                    'ACOPLADO' => 'Acoplado',
                    default => 'Chofer',
                },
                'label' => $label,
                'patente' => $row['patente'] === null ? null : (string) $row['patente'],
                'equipo_id' => $row['equipo_id'] === null ? null : (int) $row['equipo_id'],
                'km_actual' => $row['km_actual'] === null ? null : (int) $row['km_actual'],
                'empleado_id' => $row['empleado_id'] === null ? null : (int) $row['empleado_id'],
                'desde' => $row['desde'],
                'hasta' => $row['hasta'],
                'porcentaje_liquidacion' => $row['porcentaje_liquidacion'] === null ? null : (float) $row['porcentaje_liquidacion'],
                'master_percentage' => $row['empleado_id'] === null ? null : ($masterPercentages[(int) $row['empleado_id']] ?? null),
            ];
        }, $rows);
    }

    /**
     * Porcentaje vigente del maestro a la fecha de salida del viaje.
     *
     * @param list<int> $driverIds
     * @return array<int,float>
     */
    private function masterPercentagesForDrivers(int $companyId, int $tripId, array $driverIds): array
    {
        if ($driverIds === []) {
            return [];
        }

        $trip = $this->db->table('viajes_operativos')
            ->select('fecha_salida_real, fecha_salida_planificada')
            ->where('empresa_id', $companyId)
            ->where('id', $tripId)
            ->get()->getRowArray();
        $date = substr((string) ($trip['fecha_salida_real'] ?? $trip['fecha_salida_planificada'] ?? ''), 0, 10);
        if ($date === '') {
            return [];
        }

        $rows = $this->db->table('viajes_porcentajes_liquidacion_chofer')
            ->select('empleado_id, porcentaje')
            ->where('empresa_id', $companyId)
            ->whereIn('empleado_id', $driverIds)
            ->where('activo', 1)
            ->where('vigente_desde <=', $date)
            ->groupStart()
            ->where('vigente_hasta', null)
            ->orWhere('vigente_hasta >=', $date)
            ->groupEnd()
            ->orderBy('vigente_desde', 'DESC')
            ->get()->getResultArray();

        $percentages = [];
        foreach ($rows as $row) {
            $id = (int) $row['empleado_id'];
            if (! array_key_exists($id, $percentages)) {
                $percentages[$id] = (float) $row['porcentaje'];
            }
        }

        return $percentages;
    }

    /** @return list<array<string,mixed>> */
    private function legDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_tramos t')
            ->select('t.id, t.orden, t.codigo_origen_destino, t.localidad_origen_id, t.localidad_destino_id, t.cliente_id, t.origen, t.destino, t.km, t.toneladas, t.moneda, t.cotizacion, t.moneda_liquidacion, t.cotizacion_liquidacion, t.modo_liquidacion, t.toneladas_liquidacion, t.precio_unitario_liquidacion, t.flete_facturacion, t.flete_facturacion_ars, t.flete_liquidacion, t.flete_liquidacion_ars, t.fecha_inicio, t.fecha_fin, t.observaciones, c.codigo_origen AS cliente_codigo, c.origen AS cliente_origen, c.nombre AS cliente')
            ->join('clientes c', 'c.id = t.cliente_id AND c.empresa_id = t.empresa_id', 'left')
            ->where('t.empresa_id', $companyId)
            ->where('t.viaje_id', $tripId)
            ->where('t.anulado_at', null)
            ->orderBy('t.orden', 'ASC')
            ->get()->getResultArray();

        return array_map(static function (array $row): array {
            // Los tramos cargados antes de que la liquidacion tuviera su propia
            // moneda usaban la de facturacion para los dos fletes.
            $liquidationCurrency = trim((string) ($row['moneda_liquidacion'] ?? ''));
            $basisMode = (string) ($row['modo_liquidacion'] ?? '') === TripLegLiquidationBasis::POR_TONELADA
                ? TripLegLiquidationBasis::POR_TONELADA
                : TripLegLiquidationBasis::MONTO_ACORDADO;

            return [
                'id' => (int) $row['id'],
                'orden' => (int) $row['orden'],
                'codigo_origen_destino' => $row['codigo_origen_destino'] === null ? null : (int) $row['codigo_origen_destino'],
                'localidad_origen_id' => $row['localidad_origen_id'] === null ? null : (int) $row['localidad_origen_id'],
                'localidad_destino_id' => $row['localidad_destino_id'] === null ? null : (int) $row['localidad_destino_id'],
                'cliente_id' => $row['cliente_id'] === null ? null : (int) $row['cliente_id'],
                'cliente_codigo' => CustomerDisplayCode::for($row['cliente_origen'] ?? null, $row['cliente_codigo'] === null ? null : (string) $row['cliente_codigo']),
                'cliente' => $row['cliente'],
                'origen' => (string) $row['origen'],
                'destino' => (string) $row['destino'],
                'km' => $row['km'] === null ? null : (float) $row['km'],
                'toneladas' => $row['toneladas'] === null ? null : (float) $row['toneladas'],
                'moneda' => (string) $row['moneda'],
                'cotizacion' => (float) $row['cotizacion'],
                'moneda_liquidacion' => $liquidationCurrency === '' ? (string) $row['moneda'] : $liquidationCurrency,
                'cotizacion_liquidacion' => $row['cotizacion_liquidacion'] === null ? (float) $row['cotizacion'] : (float) $row['cotizacion_liquidacion'],
                'flete_facturacion' => $row['flete_facturacion'] === null ? null : (float) $row['flete_facturacion'],
                'flete_facturacion_ars' => $row['flete_facturacion_ars'] === null ? null : (float) $row['flete_facturacion_ars'],
                'flete_liquidacion' => $row['flete_liquidacion'] === null ? null : (float) $row['flete_liquidacion'],
                'flete_liquidacion_ars' => $row['flete_liquidacion_ars'] === null ? null : (float) $row['flete_liquidacion_ars'],
                // Los tramos anteriores a #533 se cargaron con un monto global.
                'modo_liquidacion' => $basisMode,
                'modo_liquidacion_label' => TripLegLiquidationBasis::labelFor($basisMode),
                'toneladas_liquidacion' => ($row['toneladas_liquidacion'] ?? null) === null ? null : (float) $row['toneladas_liquidacion'],
                'precio_unitario_liquidacion' => ($row['precio_unitario_liquidacion'] ?? null) === null ? null : (float) $row['precio_unitario_liquidacion'],
                'fecha_inicio' => $row['fecha_inicio'] === null ? null : (string) $row['fecha_inicio'],
                'fecha_fin' => $row['fecha_fin'] === null ? null : (string) $row['fecha_fin'],
                'observaciones' => $row['observaciones'],
            ];
        }, $rows);
    }

    /** @return list<array<string,mixed>> */
    private function cancelledLegDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_tramos t')
            ->select('t.id, t.orden, t.origen, t.destino, t.flete_facturacion_ars, t.flete_liquidacion_ars, t.anulado_at, t.motivo_anulacion, c.nombre AS cliente, u.nombre AS anulado_por_nombre')
            ->join('clientes c', 'c.id = t.cliente_id AND c.empresa_id = t.empresa_id', 'left')
            ->join('usuarios u', 'u.id = t.anulado_por', 'left')
            ->where('t.empresa_id', $companyId)
            ->where('t.viaje_id', $tripId)
            ->where('t.anulado_at IS NOT NULL', null, false)
            ->orderBy('t.orden', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'orden' => (int) $row['orden'],
            'origen' => (string) $row['origen'],
            'destino' => (string) $row['destino'],
            'cliente' => $row['cliente'],
            'flete_facturacion_ars' => $row['flete_facturacion_ars'] === null ? null : (float) $row['flete_facturacion_ars'],
            'flete_liquidacion_ars' => $row['flete_liquidacion_ars'] === null ? null : (float) $row['flete_liquidacion_ars'],
            'anulado_at' => (string) $row['anulado_at'],
            'anulado_por' => $row['anulado_por_nombre'],
            'motivo_anulacion' => (string) $row['motivo_anulacion'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function stopDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_paradas p')
            ->select('p.*, c.nombre AS cliente_nombre, d.alias AS domicilio_alias, d.calle AS domicilio_calle, d.localidad AS domicilio_localidad, u.nombre AS unidad_nombre, u.simbolo AS unidad_simbolo')
            ->join('clientes c', 'c.id = p.cliente_id AND c.empresa_id = p.empresa_id', 'left')
            ->join('viajes_domicilios_clientes d', 'd.id = p.domicilio_id AND d.empresa_id = p.empresa_id', 'left')
            ->join('viajes_unidades_carga u', 'u.id = p.unidad_carga_id', 'left')
            ->where('p.empresa_id', $companyId)
            ->where('p.viaje_id', $tripId)
            ->orderBy('p.orden', 'ASC')
            ->get()->getResultArray();

        return array_map(static function (array $row): array {
            $address = trim(implode(' · ', array_filter([
                (string) ($row['domicilio_alias'] ?? ''),
                (string) ($row['domicilio_calle'] ?? ''),
                (string) ($row['domicilio_localidad'] ?? ''),
            ], static fn (string $value): bool => trim($value) !== '')));

            return [
                'orden' => (int) $row['orden'],
                'tipo' => (string) $row['tipo'],
                'tipo_label' => match ((string) $row['tipo']) {
                    'CARGA' => 'Carga',
                    'DESCARGA' => 'Descarga',
                    default => 'Hito',
                },
                'ubicacion' => (string) $row['ubicacion'],
                'cliente' => $row['cliente_nombre'] === null ? null : (string) $row['cliente_nombre'],
                'domicilio' => $address !== '' ? $address : null,
                'fecha_estimada' => $row['fecha_estimada'],
                'fecha_real' => $row['fecha_real'],
                'descripcion_carga' => $row['descripcion_carga'],
                'cantidad' => $row['cantidad'],
                'unidad' => $row['unidad_nombre'] === null ? null : trim((string) $row['unidad_nombre'] . ' ' . (string) ($row['unidad_simbolo'] ?? '')),
                'observaciones' => $row['observaciones'],
            ];
        }, $rows);
    }

    /** @return list<array<string,mixed>> */
    private function fuelDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_combustible')
            ->select('id, tramo_id, fecha, litros, destino, importe, moneda, cotizacion, importe_ars, kilometraje, estacion, comprobante, observaciones')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('deleted_at', null)
            ->orderBy('fecha', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'tramo_id' => $row['tramo_id'] === null ? null : (int) $row['tramo_id'],
            'fecha' => $row['fecha'],
            'litros' => (float) $row['litros'],
            'destino' => (string) ($row['destino'] ?? TripFuelDestination::Tractor->value),
            'destino_label' => TripFuelDestination::labelFor($row['destino'] ?? null),
            'importe' => $row['importe'] === null ? null : (float) $row['importe'],
            'moneda' => (string) $row['moneda'],
            'cotizacion' => (float) $row['cotizacion'],
            'importe_ars' => $row['importe_ars'] === null ? null : (float) $row['importe_ars'],
            'sin_precio' => $row['importe'] === null,
            'kilometraje' => $row['kilometraje'] === null ? null : (int) $row['kilometraje'],
            'estacion' => $row['estacion'],
            'comprobante' => $row['comprobante'],
            'observaciones' => $row['observaciones'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function expenseDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_gastos g')
            ->select('g.id, g.tramo_id, g.fecha, g.importe, g.moneda, g.cotizacion, g.importe_ars, g.categoria_id, g.concepto_id, g.cantidad, g.importe_unitario, g.medio_pago_id, g.pagado_de_caja, g.pagado_por, g.comprobante, g.observaciones, c.nombre AS categoria, k.nombre AS concepto_catalogo, m.nombre AS medio_pago')
            ->join('viajes_categorias_gasto c', 'c.id = g.categoria_id AND c.empresa_id = g.empresa_id', 'left')
            ->join('viajes_conceptos k', 'k.id = g.concepto_id AND k.empresa_id = g.empresa_id', 'left')
            ->join('viajes_medios_pago m', 'm.id = g.medio_pago_id AND m.empresa_id = g.empresa_id', 'left')
            ->where('g.empresa_id', $companyId)
            ->where('g.viaje_id', $tripId)
            ->where('g.deleted_at', null)
            ->orderBy('g.fecha', 'ASC')
            ->orderBy('g.id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'tramo_id' => $row['tramo_id'] === null ? null : (int) $row['tramo_id'],
            'fecha' => $row['fecha'],
            'importe' => (float) $row['importe'],
            'moneda' => (string) $row['moneda'],
            'cotizacion' => (float) $row['cotizacion'],
            'importe_ars' => (float) $row['importe_ars'],
            'categoria_id' => $row['categoria_id'] === null ? null : (int) $row['categoria_id'],
            'categoria' => $row['categoria'],
            'concepto_id' => $row['concepto_id'] === null ? null : (int) $row['concepto_id'],
            'concepto_catalogo' => $row['concepto_catalogo'],
            'cantidad' => (float) $row['cantidad'],
            'importe_unitario' => $row['importe_unitario'] === null ? null : (float) $row['importe_unitario'],
            'medio_pago_id' => $row['medio_pago_id'] === null ? null : (int) $row['medio_pago_id'],
            'medio_pago' => $row['medio_pago'],
            'pagado_de_caja' => (bool) $row['pagado_de_caja'],
            'pagado_por' => (string) ($row['pagado_por'] ?? ((bool) $row['pagado_de_caja'] ? 'CAJA' : 'EMPRESA')),
            'comprobante' => $row['comprobante'],
            'observaciones' => $row['observaciones'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function cashMovementDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_caja_movimientos')
            ->select('id, tipo, fecha, importe, moneda, cotizacion, importe_ars, observaciones')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('deleted_at', null)
            ->orderBy('fecha', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'tipo' => (string) $row['tipo'],
            'fecha' => $row['fecha'],
            'importe' => (float) $row['importe'],
            'moneda' => (string) $row['moneda'],
            'cotizacion' => (float) $row['cotizacion'],
            'importe_ars' => (float) $row['importe_ars'],
            'observaciones' => $row['observaciones'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function otherEarningDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_otros_haberes h')
            ->select('h.id, h.empleado_id, h.fecha, h.concepto, h.concepto_id, h.diario_bordo_id, h.cantidad, h.importe_unitario, h.importe, h.moneda, h.cotizacion, h.importe_ars, h.observaciones, k.nombre AS concepto_catalogo, emp.nombre, emp.apellido')
            ->join('empleados emp', 'emp.id = h.empleado_id AND emp.empresa_id = h.empresa_id', 'left')
            ->join('viajes_conceptos k', 'k.id = h.concepto_id AND k.empresa_id = h.empresa_id', 'left')
            ->where('h.empresa_id', $companyId)
            ->where('h.viaje_id', $tripId)
            ->where('h.deleted_at', null)
            ->orderBy('h.fecha', 'ASC')
            ->orderBy('h.id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'empleado_id' => (int) $row['empleado_id'],
            'empleado' => trim((string) ($row['nombre'] ?? '') . ' ' . (string) ($row['apellido'] ?? '')),
            'fecha' => $row['fecha'],
            'concepto' => (string) $row['concepto'],
            'concepto_id' => $row['concepto_id'] === null ? null : (int) $row['concepto_id'],
            'concepto_catalogo' => $row['concepto_catalogo'],
            'diario_bordo_id' => $row['diario_bordo_id'] === null ? null : (int) $row['diario_bordo_id'],
            'generado_por_diario' => $row['diario_bordo_id'] !== null,
            'cantidad' => (float) $row['cantidad'],
            'importe_unitario' => $row['importe_unitario'] === null ? null : (float) $row['importe_unitario'],
            'importe' => (float) $row['importe'],
            'moneda' => (string) $row['moneda'],
            'cotizacion' => (float) $row['cotizacion'],
            'importe_ars' => (float) $row['importe_ars'],
            'observaciones' => $row['observaciones'],
        ], $rows);
    }

    /** @return list<array<string,mixed>> */
    private function logbookDetails(int $companyId, int $tripId): array
    {
        $rows = $this->db->table('viaje_operativo_diario_bordo d')
            ->select('d.id, d.tipo, d.orden, d.ubicacion, d.empleado_id, d.concepto_id, d.llegada, d.salida, d.horas_libres, d.dias_calculados, d.dias_ajustados, d.motivo_ajuste, d.observaciones, emp.nombre, emp.apellido, k.nombre AS concepto_catalogo, COALESCE(h.importe_unitario, k.importe_unitario) AS importe_unitario, COALESCE(h.moneda, k.moneda) AS moneda, h.id AS haber_id, h.importe_ars AS haber_importe_ars')
            ->join('empleados emp', 'emp.id = d.empleado_id AND emp.empresa_id = d.empresa_id', 'left')
            ->join('viajes_conceptos k', 'k.id = d.concepto_id AND k.empresa_id = d.empresa_id', 'left')
            ->join('viaje_operativo_otros_haberes h', 'h.diario_bordo_id = d.id AND h.empresa_id = d.empresa_id AND h.deleted_at IS NULL', 'left')
            ->where('d.empresa_id', $companyId)
            ->where('d.viaje_id', $tripId)
            ->where('d.deleted_at', null)
            ->orderBy('d.orden', 'ASC')
            ->orderBy('d.id', 'ASC')
            ->get()->getResultArray();

        return array_map(static function (array $row): array {
            $calculated = $row['dias_calculados'] === null ? null : (float) $row['dias_calculados'];
            $adjusted = $row['dias_ajustados'] === null ? null : (float) $row['dias_ajustados'];
            $type = (string) $row['tipo'];
            $presence = null;
            if ($row['salida'] !== null) {
                $arrival = new \DateTimeImmutable(substr((string) $row['llegada'], 0, 10));
                $departure = new \DateTimeImmutable(substr((string) $row['salida'], 0, 10));
                $presence = (int) $arrival->diff($departure)->format('%a');
            }

            return [
                'id' => (int) $row['id'],
                'tipo' => $type,
                'tipo_label' => match ($type) {
                    'CARGA' => 'Carga',
                    'FRONTERA' => 'Frontera',
                    'CLIENTE' => 'Cliente / descarga',
                    default => $type,
                },
                'orden' => (int) $row['orden'],
                'ubicacion' => (string) $row['ubicacion'],
                'empleado_id' => (int) $row['empleado_id'],
                'empleado' => trim((string) ($row['nombre'] ?? '') . ' ' . (string) ($row['apellido'] ?? '')),
                'concepto_id' => (int) $row['concepto_id'],
                'concepto' => (string) ($row['concepto_catalogo'] ?? ''),
                'llegada' => $row['llegada'],
                'salida' => $row['salida'],
                'horas_libres' => (int) $row['horas_libres'],
                'dias_permanencia' => $presence,
                'dias_calculados' => $calculated,
                'dias_ajustados' => $adjusted,
                'dias_liquidados' => $adjusted ?? $calculated,
                'motivo_ajuste' => $row['motivo_ajuste'],
                'observaciones' => $row['observaciones'],
                'importe_unitario' => $row['importe_unitario'] === null ? null : (float) $row['importe_unitario'],
                'moneda' => $row['moneda'] === null ? null : (string) $row['moneda'],
                'haber_id' => $row['haber_id'] === null ? null : (int) $row['haber_id'],
                'importe_ars' => $row['haber_importe_ars'] === null ? null : (float) $row['haber_importe_ars'],
            ];
        }, $rows);
    }

    /** @return array<string,mixed> */
    private function costOptions(int $companyId): array
    {
        $categories = $this->db->table('viajes_categorias_gasto')
            ->select('id, nombre')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->orderBy('nombre', 'ASC')
            ->get()->getResultArray();
        $methods = $this->db->table('viajes_medios_pago')
            ->select('id, nombre')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->orderBy('nombre', 'ASC')
            ->get()->getResultArray();
        $concepts = $this->db->table('viajes_conceptos')
            ->select('id, nombre, categoria, unidad, importe_unitario, moneda, permite_editar_importe')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->orderBy('nombre', 'ASC')
            ->get()->getResultArray();
        $conceptOptions = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'label' => (string) $row['nombre'],
            'categoria' => strtoupper((string) $row['categoria']),
            'unit' => strtoupper((string) $row['unidad']),
            'amount' => (float) $row['importe_unitario'],
            'currency' => strtoupper((string) $row['moneda']),
            'editable' => (int) $row['permite_editar_importe'] === 1,
        ], $concepts);
        $currencies = $this->db->table('viajes_monedas')
            ->select('codigo, nombre')
            ->where('activo', 1)
            ->orderBy('codigo', 'ASC')
            ->get()->getResultArray();
        $exchangeRates = $this->exchangeRates($companyId);
        $customers = $this->db->table('clientes')
            ->select('id, origen, codigo_origen, nombre')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->orderBy('nombre', 'ASC')
            ->get()->getResultArray();

        return [
            'expenseCategories' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['nombre'],
            ], $categories),
            'paymentMethods' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['nombre'],
            ], $methods),
            'expenseConcepts' => array_values(array_filter(
                $conceptOptions,
                static fn (array $concept): bool => in_array($concept['categoria'], ['GASTO', 'AMBOS'], true),
            )),
            'earningConcepts' => array_values(array_filter(
                $conceptOptions,
                static fn (array $concept): bool => in_array($concept['categoria'], ['HABER', 'AMBOS'], true),
            )),
            'currencies' => array_map(static function (array $row) use ($exchangeRates): array {
                $code = strtoupper((string) $row['codigo']);

                return [
                    'code' => $code,
                    'label' => (string) $row['nombre'],
                    'rate' => $code === 'ARS' ? 1.0 : ($exchangeRates[$code] ?? null),
                ];
            }, $currencies),
            'customers' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['nombre'],
                'code' => CustomerDisplayCode::for($row['origen'] ?? null, $row['codigo_origen'] === null ? null : (string) $row['codigo_origen']),
            ], $customers),
        ];
    }

    /** @param list<array<string,mixed>> $assignments */
    private function roleLabel(array $assignments, string $role): ?string
    {
        $labels = $this->roleLabels($assignments, $role);

        return $labels[0] ?? null;
    }

    /**
     * @param list<array<string,mixed>> $assignments
     * @return list<string>
     */
    private function roleLabels(array $assignments, string $role): array
    {
        $labels = [];
        foreach ($assignments as $assignment) {
            if ((string) $assignment['rol'] !== $role) {
                continue;
            }
            $label = $role === 'CHOFER'
                ? trim((string) ($assignment['nombre'] ?? '') . ' ' . (string) ($assignment['apellido'] ?? ''))
                : $this->equipmentLabel($assignment);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /** @return array<string,float> */
    private function exchangeRates(int $companyId): array
    {
        $rows = $this->db->table('viajes_cotizaciones')
            ->select('moneda, cotizacion')
            ->where('empresa_id', $companyId)
            ->get()->getResultArray();

        $rates = [];
        foreach ($rows as $row) {
            $rates[strtoupper((string) $row['moneda'])] = (float) $row['cotizacion'];
        }

        return $rates;
    }

    /** @param array<string,mixed> $row */
    private function equipmentLabel(array $row): string
    {
        $plate = trim((string) ($row['patente'] ?? ''));
        $code = trim((string) ($row['codigo'] ?? ''));

        return $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code;
    }
}
