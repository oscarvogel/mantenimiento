<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\WorkOrderDashboardReadModel;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

final class CodeIgniterWorkOrderDashboardReadModel implements WorkOrderDashboardReadModel
{
    private const DELAY_DAYS = 3;
    private const OPEN_STATES = ['EMITIDA', 'EN_PROCESO', 'ESPERA_REPUESTOS'];

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function search(ActorContext $actor, array $filters, int $page, int $perPage): array
    {
        $base = fn (): BaseBuilder => $this->filteredBuilder($actor, $filters);
        $total = $base()->countAllResults();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);

        $items = $base()
            ->orderBy("CASE o.estado WHEN 'EN_PROCESO' THEN 1 WHEN 'ESPERA_REPUESTOS' THEN 2 WHEN 'EMITIDA' THEN 3 ELSE 4 END", '', false)
            ->orderBy('o.fecha_apertura', 'ASC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()->getResultArray();

        $orderIds = array_map(static fn (array $row): int => (int) $row['id'], $items);
        $tasksByOrder = $this->tasksByOrder($orderIds);
        $partsByOrder = $this->partsByOrder($orderIds);
        $costLinesByOrder = $this->costLinesByOrder((int) $actor->companyId(), $orderIds);
        foreach ($items as &$row) {
            $ageDays = max(0, (int) ($row['antiguedad_dias'] ?? 0));
            $row['antiguedad_dias'] = $ageDays;
            $row['demorada'] = in_array((string) $row['estado'], self::OPEN_STATES, true) && $ageDays >= self::DELAY_DAYS;
            $row['tareas'] = $tasksByOrder[(int) $row['id']] ?? [];
            $row['repuestos'] = $partsByOrder[(int) $row['id']] ?? [];
            $row['cost_lines'] = $costLinesByOrder[(int) $row['id']] ?? [];
        }
        unset($row);

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
            'kpis' => $this->kpis($actor),
            'branches' => $this->branches($actor),
            'owners' => $this->owners((int) $actor->companyId()),
            'delayDays' => self::DELAY_DAYS,
        ];
    }

    private function filteredBuilder(ActorContext $actor, array $filters): BaseBuilder
    {
        $builder = $this->baseBuilder($actor);
        $this->applySearchTerm($builder, trim((string) ($filters['q'] ?? '')));
        $status = strtoupper(trim((string) ($filters['status'] ?? '')));
        if ($status !== '') {
            $builder->where('o.estado', $status);
        }
        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0) {
            $builder->where('o.sucursal_id', $branchId);
        }
        $ownerId = (int) ($filters['owner_id'] ?? 0);
        if ($ownerId > 0) {
            $builder->where('o.responsable_usuario_id', $ownerId);
        }
        // Vistas de las píldoras del listado: cada una usa el mismo criterio que su contador en kpis().
        $attention = $filters['attention'] ?? '';
        if ($attention === 'delayed') {
            $builder->whereIn('o.estado', self::OPEN_STATES)
                ->where('DATEDIFF(CURDATE(), DATE(o.fecha_apertura)) >=', self::DELAY_DAYS, false);
        } elseif ($attention === 'open') {
            $builder->whereIn('o.estado', self::OPEN_STATES);
        } elseif ($attention === 'finished-today') {
            $builder->where('o.estado', 'FINALIZADA')->where('DATE(o.fecha_finalizacion) = CURDATE()', null, false);
        }

        return $builder;
    }

    /**
     * Búsqueda general del tablero: número, código y patente del equipo más el texto
     * escrito por el usuario (diagnóstico, observaciones y trabajo realizado de la OT,
     * y descripción solicitada / trabajo realizado / observaciones de sus tareas).
     *
     * Las tareas entran por `EXISTS` y no por `JOIN` a propósito: el filtro decide si la
     * OT aparece, nunca agrega filas al resultado, así que `countAllResults()` cuenta
     * órdenes y no órdenes-tareas. Mismo patrón que el historial por equipo.
     */
    private function applySearchTerm(BaseBuilder $builder, string $q): void
    {
        if ($q === '') {
            return;
        }

        $escaped = $this->database->escapeLikeString($q);
        $needle = $this->database->escape('%' . $escaped . '%');

        $builder->groupStart()
            ->like('o.numero', $q)
            ->orLike('e.codigo', $q)
            ->orLike('e.patente', $q)
            ->orLike('o.diagnostico', $q)
            ->orLike('o.trabajo_realizado', $q)
            ->orLike('o.observaciones', $q)
            ->orWhere("EXISTS (SELECT 1 FROM orden_tareas dt WHERE dt.empresa_id = o.empresa_id AND dt.orden_id = o.id AND (dt.descripcion_solicitada LIKE {$needle} ESCAPE '!' OR dt.trabajo_realizado LIKE {$needle} ESCAPE '!' OR dt.observaciones LIKE {$needle} ESCAPE '!'))", null, false)
            ->groupEnd();
    }

    private function baseBuilder(ActorContext $actor): BaseBuilder
    {
        $companyId = (int) $actor->companyId();
        $builder = $this->database->table('ordenes_trabajo o')
            ->select("o.id, o.numero, o.origen, o.prioridad, o.estado, o.sucursal_id, o.equipo_id, o.tipo_servicio_id, o.responsable_usuario_id, o.fecha_apertura, o.fecha_inicio, o.fecha_finalizacion, o.km_ingreso, o.horas_ingreso, o.diagnostico, o.observaciones, o.costo_mano_obra, o.costo_repuestos, o.otros_costos, o.costo_total, o.costo_sin_monto_motivo, o.moneda_original, o.importe_original, o.tipo_cambio_ars, o.fecha_tipo_cambio, o.origen_tipo_cambio, o.importe_ars, e.codigo equipo_codigo, e.patente equipo_patente, e.km_actual equipo_km_actual, e.horas_actuales equipo_horas_actuales, s.nombre sucursal_nombre, CASE WHEN o.origen = 'CORRECTIVO' THEN 'OT correctiva' ELSE ts.nombre END servicio_nombre, u.nombre responsable_nombre, DATEDIFF(CURDATE(), DATE(o.fecha_apertura)) antiguedad_dias", false)
            ->join('equipos e', 'e.id = o.equipo_id AND e.empresa_id = o.empresa_id', 'inner')
            ->join('sucursales s', 's.id = o.sucursal_id AND s.empresa_id = o.empresa_id', 'inner')
            ->join('tipos_servicio ts', 'ts.id = o.tipo_servicio_id', 'left')
            ->join('usuarios u', 'u.id = o.responsable_usuario_id', 'left')
            ->where('o.empresa_id', $companyId);

        if (! $actor->hasAllCompanyBranches()) {
            $branchIds = $actor->branchIds();
            if ($branchIds === []) {
                $builder->where('1 = 0', null, false);
            } else {
                $builder->whereIn('o.sucursal_id', $branchIds);
            }
        }
        if (! $actor->hasPermission('ordenes.ver') && $actor->hasPermission('ordenes.mi_trabajo')) {
            $builder->where('o.responsable_usuario_id', $actor->userId());
        }

        return $builder;
    }

    /** @param list<int> $orderIds @return array<int,list<array<string,mixed>>> */
    private function tasksByOrder(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = $this->database->table('orden_tareas')
            ->select('id, orden_id, descripcion_solicitada, estado, trabajo_realizado')
            ->whereIn('orden_id', $orderIds)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['orden_id']][] = $row;
        }

        return $grouped;
    }

    /** @param list<int> $orderIds @return array<int,list<array<string,mixed>>> */
    private function partsByOrder(array $orderIds): array
    {
        if ($orderIds === [] || ! $this->database->tableExists('orden_repuestos')) return [];
        $rows = $this->database->table('orden_repuestos r')
            ->select('r.id, r.orden_id, r.codigo, r.descripcion, r.marca, r.cantidad, r.precio_unitario, r.garantia_fecha, r.garantia_km, r.garantia_horas, p.razon_social proveedor_nombre')
            ->join('proveedores p', 'p.id = r.proveedor_id AND p.empresa_id = r.empresa_id', 'left')
            ->whereIn('r.orden_id', $orderIds)->orderBy('r.id', 'ASC')->get()->getResultArray();
        $grouped = [];
        foreach ($rows as $row) $grouped[(int) $row['orden_id']][] = $row;
        return $grouped;
    }

    /**
     * Snapshot de costos aplicados (`orden_costos`) por lote para las órdenes de la página.
     * El filtro por empresa es explícito: una fila con `orden_id` compartido pero de otra
     * empresa en datos sucios no se expone.
     *
     * @param list<int> $orderIds
     * @return array<int,list<array<string,mixed>>>
     */
    private function costLinesByOrder(int $companyId, array $orderIds): array
    {
        if ($orderIds === [] || ! $this->database->tableExists('orden_costos')) {
            return [];
        }

        $rows = $this->database->table('orden_costos')
            ->select('orden_id, categoria, nombre, cantidad, importe_unitario, importe, origen_precio')
            ->where('empresa_id', $companyId)
            ->whereIn('orden_id', $orderIds)
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['orden_id']][] = $row;
        }

        return $grouped;
    }

    /** @return array<string,int> */
    private function kpis(ActorContext $actor): array
    {
        $countState = function (string $state) use ($actor): int {
            return $this->baseBuilder($actor)->where('o.estado', $state)->countAllResults();
        };
        $open = $this->baseBuilder($actor)->whereIn('o.estado', self::OPEN_STATES)->countAllResults();
        $delayed = $this->baseBuilder($actor)->whereIn('o.estado', self::OPEN_STATES)
            ->where('DATEDIFF(CURDATE(), DATE(o.fecha_apertura)) >=', self::DELAY_DAYS, false)->countAllResults();
        $finishedToday = $this->baseBuilder($actor)->where('o.estado', 'FINALIZADA')
            ->where('DATE(o.fecha_finalizacion) = CURDATE()', null, false)->countAllResults();

        return [
            'open' => $open,
            'issued' => $countState('EMITIDA'),
            'inProgress' => $countState('EN_PROCESO'),
            'waitingParts' => $countState('ESPERA_REPUESTOS'),
            'delayed' => $delayed,
            'finishedToday' => $finishedToday,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function branches(ActorContext $actor): array
    {
        $builder = $this->database->table('sucursales')->select('id, codigo, nombre')
            ->where('empresa_id', (int) $actor->companyId())->where('estado', 1)->where('deleted_at', null);
        if (! $actor->hasAllCompanyBranches()) {
            $ids = $actor->branchIds();
            if ($ids === []) { return []; }
            $builder->whereIn('id', $ids);
        }
        return $builder->orderBy('nombre')->get()->getResultArray();
    }

    /** @return list<array<string,mixed>> */
    private function owners(int $companyId): array
    {
        return $this->database->table('usuarios')->select('id, nombre')
            ->where('empresa_id', $companyId)->where('activo', 1)->where('deleted_at', null)
            ->orderBy('nombre')->get()->getResultArray();
    }
}
