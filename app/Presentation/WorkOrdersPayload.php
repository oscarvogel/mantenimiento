<?php

declare(strict_types=1);

namespace App\Presentation;

final class WorkOrdersPayload
{
    /** @param array<string,mixed> $source @param array<string,mixed> $filters @param array<string,bool> $can @param array<string,mixed> $costs */
    public function build(array $source, array $filters, array $can, array $costs = []): array
    {
        $base = base_url('mantenimiento/ordenes');
        $query = array_filter([
            'q' => $filters['q'] ?? '',
            'estado' => $filters['status'] ?? '',
            'sucursal_id' => $filters['branch_id'] ?? null,
            'responsable_id' => $filters['owner_id'] ?? null,
            'atencion' => $filters['attention'] ?? '',
            'per_page' => $source['perPage'] ?? 25,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $templates = $costs['templates'] ?? [];

        $items = array_map(static function (array $row) use ($templates): array {
            $id = (int) $row['id'];
            return [
                'id' => $id,
                'number' => (string) $row['numero'],
                'origin' => (string) $row['origen'],
                'priority' => (string) $row['prioridad'],
                'status' => (string) $row['estado'],
                'equipmentCode' => (string) $row['equipo_codigo'],
                'plate' => $row['equipo_patente'],
                'branchName' => (string) $row['sucursal_nombre'],
                'serviceName' => $row['servicio_nombre'] ?: 'Sin servicio',
                'ownerName' => $row['responsable_nombre'] ?: 'Sin asignar',
                'openedAt' => (string) $row['fecha_apertura'],
                'startedAt' => $row['fecha_inicio'] ?: null,
                'finishedAt' => $row['fecha_finalizacion'] ?: null,
                'ageDays' => (int) $row['antiguedad_dias'],
                'delayed' => (bool) $row['demorada'],
                'entryKm' => $row['km_ingreso'] === null ? null : (int) $row['km_ingreso'],
                'entryHours' => $row['horas_ingreso'],
                'currentKm' => $row['equipo_km_actual'] === null ? null : (int) $row['equipo_km_actual'],
                'currentHours' => $row['equipo_horas_actuales'],
                'diagnosis' => $row['diagnostico'] ?: null,
                'notes' => $row['observaciones'] ?: null,
                'costs' => [
                    'labor' => (float) ($row['costo_mano_obra'] ?? 0),
                    'parts' => (float) ($row['costo_repuestos'] ?? 0),
                    'other' => (float) ($row['otros_costos'] ?? 0),
                    'total' => (float) ($row['costo_total'] ?? 0),
                ],
                'historicalCost' => [
                    'currency' => $row['moneda_original'] ?: null,
                    'originalAmount' => $row['importe_original'] === null ? null : (float) $row['importe_original'],
                    'exchangeRateArs' => $row['tipo_cambio_ars'] === null ? null : (float) $row['tipo_cambio_ars'],
                    'exchangeRateDate' => $row['fecha_tipo_cambio'] ?: null,
                    'exchangeRateSource' => $row['origen_tipo_cambio'] ?: null,
                    'amountArs' => $row['importe_ars'] === null ? null : (float) $row['importe_ars'],
                ],
                'tasks' => array_map(static fn (array $task): array => [
                    'id' => (int) $task['id'],
                    'description' => (string) $task['descripcion_solicitada'],
                    'status' => (string) $task['estado'],
                    'workPerformed' => $task['trabajo_realizado'] ?: null,
                ], $row['tareas'] ?? []),
                // Conceptos de costo que el tipo de servicio de esta orden trae precargados.
                'costTemplate' => $templates[$id] ?? [],
                'costLines' => array_map(static fn (array $line): array => [
                    'category' => (string) $line['categoria'],
                    'name' => (string) $line['nombre'],
                    'quantity' => (float) $line['cantidad'],
                    'unitPrice' => (float) $line['importe_unitario'],
                    'amount' => (float) $line['importe'],
                    'priceOrigin' => (string) $line['origen_precio'],
                ], $row['cost_lines'] ?? []),
                'parts' => array_map(static fn (array $part): array => [
                    'id' => (int) $part['id'],
                    'code' => $part['codigo'] ?: null,
                    'description' => (string) $part['descripcion'],
                    'brand' => $part['marca'] ?: null,
                    'quantity' => (float) $part['cantidad'],
                    'unitPrice' => (float) $part['precio_unitario'],
                    'supplierName' => $part['proveedor_nombre'] ?: null,
                    'warrantyDate' => $part['garantia_fecha'] ?: null,
                    'warrantyKm' => $part['garantia_km'] === null ? null : (int) $part['garantia_km'],
                    'warrantyHours' => $part['garantia_horas'] === null ? null : (float) $part['garantia_horas'],
                ], $row['repuestos'] ?? []),
                'routes' => [
                    'print' => base_url('mantenimiento/ordenes/' . $id . '/imprimir'),
                    'start' => base_url('mantenimiento/ordenes/' . $id . '/iniciar'),
                    'waitParts' => base_url('mantenimiento/ordenes/' . $id . '/esperar-repuestos'),
                    'resume' => base_url('mantenimiento/ordenes/' . $id . '/reanudar'),
                    'cancel' => base_url('mantenimiento/ordenes/' . $id . '/cancelar'),
                    'close' => base_url('mantenimiento/ordenes/' . $id . '/cerrar'),
                ],
            ];
        }, $source['items'] ?? []);

        return [
            'routes' => [
                'index' => $base,
                'maintenance' => base_url('mantenimiento'),
                'registerCorrective' => base_url('mantenimiento/ordenes/correctivas'),
                'importDocument' => base_url('mantenimiento/ordenes/importar'),
            ],
            'filters' => [
                'q' => $filters['q'] ?? '',
                'status' => $filters['status'] ?? '',
                'branchId' => $filters['branch_id'] ?? '',
                'ownerId' => $filters['owner_id'] ?? '',
                'attention' => $filters['attention'] ?? '',
            ],
            'can' => $can + ['useCostConcepts' => (bool) ($costs['enabled'] ?? false)],
            'costConcepts' => $costs['concepts'] ?? [],
            'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
            'kpis' => $source['kpis'] ?? [],
            'delayDays' => (int) ($source['delayDays'] ?? 0),
            'branches' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['nombre']], $source['branches'] ?? []),
            'owners' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['nombre']], $source['owners'] ?? []),
            'correctiveEquipments' => $source['correctiveEquipments'] ?? [],
            'orders' => $items,
            'pagination' => [
                'page' => (int) ($source['page'] ?? 1),
                'totalPages' => (int) ($source['totalPages'] ?? 1),
                'total' => (int) ($source['total'] ?? 0),
                'perPage' => (int) ($source['perPage'] ?? 25),
                'previousUrl' => ((int) ($source['page'] ?? 1)) > 1 ? $base . '?' . http_build_query([...$query, 'page' => (int) $source['page'] - 1]) : null,
                'nextUrl' => ((int) ($source['page'] ?? 1)) < ((int) ($source['totalPages'] ?? 1)) ? $base . '?' . http_build_query([...$query, 'page' => (int) $source['page'] + 1]) : null,
            ],
        ];
    }
}
