<?php

declare(strict_types=1);

namespace App\Application\Gerencial;

use App\Application\Gerencial\Port\MaintenanceCostReadModel;
use App\Application\Identity\ActorContext;
use App\Application\Trips\ClosedTripResultFilters;
use App\Application\Trips\GetClosedTripResults;
use App\Domain\WorkOrders\MaintenanceCostSummary;
use App\Domain\WorkOrders\WorkOrderMaintenanceCost;

/**
 * Resultado de viajes cerrados + costo de mantenimiento de las OT finalizadas.
 *
 * Coordina dos contextos sin mezclar sus tablas:
 * - Viajes aporta el resultado operativo ya existente (`GetClosedTripResults`).
 * - WorkOrders aporta el costo histórico de las OT vía un puerto de lectura.
 *
 * El margen de viajes no se toca: se conserva tal cual y se agrega
 * `margin_after_maintenance`. Con filtro por cliente o chofer el mantenimiento
 * del camión se muestra aparte y no se resta del margen filtrado, porque no es
 * atribuible a ese subconjunto comercial.
 */
final class GetTripsResultWithMaintenance
{
    public function __construct(
        private readonly GetClosedTripResults $trips,
        private readonly MaintenanceCostReadModel $maintenance,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, ClosedTripResultFilters $filters, int $page = 1): array
    {
        $payload = $this->trips->execute($actor, $filters, $page);

        $companyId = (int) $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        $blocked = $filters->isCommercialSubset();

        $tripEquipmentIds = $this->equipmentIds($payload['equipment'] ?? []);
        $scopeEquipmentIds = null;
        if ($blocked) {
            $scopeEquipmentIds = $tripEquipmentIds;
            // Si el usuario pidió explícitamente un equipo, se muestra su
            // mantenimiento como dato informativo aunque no tenga viajes en el
            // subconjunto filtrado.
            if ($filters->equipmentId !== null && ! in_array($filters->equipmentId, $scopeEquipmentIds, true)) {
                $scopeEquipmentIds[] = $filters->equipmentId;
            }
        }

        $rows = $branchIds === [] || $scopeEquipmentIds === []
            ? []
            : $this->maintenance->orders(
                $companyId,
                $branchIds,
                $filters->from,
                $filters->to,
                $scopeEquipmentIds,
                $filters->branchId,
                $filters->equipmentId,
            );

        $costs = array_map(
            static fn (array $row): WorkOrderMaintenanceCost => WorkOrderMaintenanceCost::fromRow($row),
            $rows,
        );
        $byEquipment = $this->groupByEquipment($costs);
        $total = MaintenanceCostSummary::aggregate($costs, $filters->includeParts);

        $payload['equipment'] = $this->mergeEquipment(
            $payload['equipment'] ?? [],
            $byEquipment,
            $filters,
            $blocked,
        );
        $payload['options']['equipment'] = $this->mergeEquipmentOptions(
            $payload['options']['equipment'] ?? [],
            $byEquipment,
        );

        $margin = $payload['summary']['margin'] ?? null;
        $revenue = $payload['summary']['revenue'] ?? null;
        $applied = ! $blocked && $total['cost'] !== null;
        $marginAfter = $applied && $margin !== null
            ? round((float) $margin - (float) $total['cost'], 2)
            : null;

        $payload['summary']['maintenance'] = $total;
        $payload['summary']['margin_after_maintenance'] = $marginAfter;
        $payload['summary']['margin_after_maintenance_pct'] = $marginAfter !== null && $revenue !== null && $revenue > 0
            ? round($marginAfter / (float) $revenue * 100, 1)
            : null;
        $payload['summary']['maintenance_applied'] = $applied;
        $payload['summary']['maintenance_informational'] = $blocked;

        $links = $this->observationLinks($filters);
        $payload['links'] = ($payload['links'] ?? []) + $links;

        $payload['maintenance'] = [
            'include_parts' => $filters->includeParts,
            'attribution_blocked' => $blocked,
            'attribution_message' => $blocked
                ? 'El mantenimiento es del camión, no del subconjunto de viajes filtrado por cliente o chofer. Se muestra como dato informativo y no se descuenta del margen filtrado.'
                : null,
            'zero_ambiguity' => 'El cierre de OT guarda 0 cuando no se informa el costo. El sistema no puede distinguir un cero voluntario de un monto omitido: todo cero se informa como «Sin monto / revisar» y no confirma que el trabajo haya sido gratuito.',
            'overlap_warning' => 'No existe un vínculo verificable entre los gastos de viaje y las OT. No se deduplica por fecha o importe: si una misma reparación se cargó en ambos circuitos, puede aparecer dos veces. Revisá el comprobante antes de tomar el resultado como definitivo.',
            'missing_amount_total' => $total['orders_without_amount'],
            'missing_conversion_total' => $total['orders_without_conversion'],
            'missing_parts_total' => $total['orders_without_parts_breakdown'],
            'maintenance_only_equipment' => count(array_filter(
                $payload['equipment'],
                static fn (array $group): bool => (int) ($group['trips'] ?? 0) === 0,
            )),
            'equipment_with_maintenance' => count($byEquipment),
            'can_open_orders' => $actor->hasPermission('ordenes.ver'),
            'links' => $links,
        ];

        return $payload;
    }

    /**
     * @param list<array<string,mixed>> $groups
     * @param array<int,list<WorkOrderMaintenanceCost>> $byEquipment
     * @return list<array<string,mixed>>
     */
    private function mergeEquipment(array $groups, array $byEquipment, ClosedTripResultFilters $filters, bool $blocked): array
    {
        $result = [];
        $seen = [];
        foreach ($groups as $group) {
            $equipmentId = $group['equipment_id'] ?? null;
            $costs = $equipmentId !== null ? ($byEquipment[(int) $equipmentId] ?? []) : [];
            $result[] = $this->enrich($group, $costs, $filters, $blocked, $equipmentId === null ? null : (int) $equipmentId);
            if ($equipmentId !== null) {
                $seen[(int) $equipmentId] = true;
            }
        }

        if (! $blocked || $filters->equipmentId !== null) {
            foreach ($byEquipment as $equipmentId => $costs) {
                if (isset($seen[(int) $equipmentId])) {
                    continue;
                }
                $result[] = $this->enrich($this->emptyEquipmentGroup((int) $equipmentId, $costs[0]->equipmentLabel), $costs, $filters, $blocked, (int) $equipmentId);
            }
        }

        usort($result, static function (array $a, array $b): int {
            $aTrips = (int) ($a['trips'] ?? 0) > 0;
            $bTrips = (int) ($b['trips'] ?? 0) > 0;
            if ($aTrips !== $bTrips) {
                return $aTrips ? -1 : 1;
            }
            $aValue = $a['margin_after_maintenance'] ?? $a['margin'] ?? null;
            $bValue = $b['margin_after_maintenance'] ?? $b['margin'] ?? null;
            if ($aValue === null && $bValue === null) {
                return (float) ($b['maintenance']['cost'] ?? 0) <=> (float) ($a['maintenance']['cost'] ?? 0);
            }
            if ($aValue === null) {
                return 1;
            }
            if ($bValue === null) {
                return -1;
            }

            return (float) $bValue <=> (float) $aValue;
        });

        return $result;
    }

    /**
     * @param array<string,mixed> $group
     * @param list<WorkOrderMaintenanceCost> $costs
     * @return array<string,mixed>
     */
    private function enrich(array $group, array $costs, ClosedTripResultFilters $filters, bool $blocked, ?int $equipmentId): array
    {
        $maintenance = MaintenanceCostSummary::aggregate($costs, $filters->includeParts);
        $margin = $group['margin'] ?? null;
        $revenue = $group['revenue'] ?? null;
        $applied = ! $blocked && $maintenance['cost'] !== null;
        $marginAfter = $applied && $margin !== null
            ? round((float) $margin - (float) $maintenance['cost'], 2)
            : null;

        $group['maintenance'] = $maintenance;
        $group['margin_after_maintenance'] = $marginAfter;
        $group['margin_after_maintenance_pct'] = $marginAfter !== null && $revenue !== null && $revenue > 0
            ? round($marginAfter / (float) $revenue * 100, 1)
            : null;
        $group['maintenance_applied'] = $applied;
        $group['maintenance_informational'] = $blocked;
        $group['has_trips'] = (int) ($group['trips'] ?? 0) > 0;
        $group['equipment_id'] = $equipmentId;
        $group['links'] = [
            'missing_amount' => $this->observationUrl('sin_monto', $filters, $equipmentId),
            'missing_conversion' => $this->observationUrl('sin_conversion', $filters, $equipmentId),
            'missing_parts' => $this->observationUrl('sin_desglose', $filters, $equipmentId),
        ];

        return $group;
    }

    /** @return array<string,mixed> */
    private function emptyEquipmentGroup(int $equipmentId, string $label): array
    {
        return [
            'key' => 'equipment:' . $equipmentId,
            'equipment_id' => $equipmentId,
            'label' => $label,
            'trips' => 0,
            'trips_with_result' => 0,
            'trips_without_result' => 0,
            'revenue' => null,
            'fuel' => null,
            'expenses' => null,
            'commission' => null,
            'other_earnings' => null,
            'operating_cost' => null,
            'margin' => null,
            'margin_pct' => null,
            'km' => null,
            'liters' => null,
            'liters_per_100' => null,
            'revenue_per_km' => null,
            'cost_per_km' => null,
            'fuel_per_km' => null,
            'margin_per_km' => null,
            'cost_per_liter' => null,
            'tonnage' => null,
        ];
    }

    /**
     * @param list<array<string,mixed>> $groups
     * @return list<int>
     */
    private function equipmentIds(array $groups): array
    {
        $ids = [];
        foreach ($groups as $group) {
            $id = $group['equipment_id'] ?? null;
            if ($id !== null) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param list<WorkOrderMaintenanceCost> $costs
     * @return array<int,list<WorkOrderMaintenanceCost>>
     */
    private function groupByEquipment(array $costs): array
    {
        $grouped = [];
        foreach ($costs as $cost) {
            $grouped[$cost->equipmentId][] = $cost;
        }

        return $grouped;
    }

    /**
     * @param list<array<string,mixed>> $options
     * @param array<int,list<WorkOrderMaintenanceCost>> $byEquipment
     * @return list<array<string,mixed>>
     */
    private function mergeEquipmentOptions(array $options, array $byEquipment): array
    {
        $known = [];
        foreach ($options as $option) {
            $known[(int) $option['id']] = true;
        }
        foreach ($byEquipment as $equipmentId => $costs) {
            if (isset($known[(int) $equipmentId])) {
                continue;
            }
            $options[] = [
                'id' => (int) $equipmentId,
                'label' => $costs[0]->equipmentLabel,
                'hint' => 'Solo mantenimiento en el período',
            ];
        }

        usort($options, static fn (array $a, array $b): int => strcmp((string) $a['label'], (string) $b['label']));

        return $options;
    }

    /** @return array<string,string> */
    private function observationLinks(ClosedTripResultFilters $filters): array
    {
        return [
            'missing_amount' => $this->observationUrl('sin_monto', $filters, $filters->equipmentId),
            'missing_conversion' => $this->observationUrl('sin_conversion', $filters, $filters->equipmentId),
            'missing_parts' => $this->observationUrl('sin_desglose', $filters, $filters->equipmentId),
        ];
    }

    private function observationUrl(string $reason, ClosedTripResultFilters $filters, ?int $equipmentId): string
    {
        $query = array_filter([
            'desde' => $filters->from,
            'hasta' => $filters->to,
            'sucursal' => $filters->branchId,
            'equipo' => $equipmentId,
            'motivo' => $reason,
            'incluir_repuestos' => $filters->includeParts ? null : '0',
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return base_url('gerencial/viajes/ordenes-sin-monto') . '?' . http_build_query($query);
    }
}
