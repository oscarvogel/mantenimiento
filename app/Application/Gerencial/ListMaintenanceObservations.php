<?php

declare(strict_types=1);

namespace App\Application\Gerencial;

use App\Application\Gerencial\Port\MaintenanceCostReadModel;
use App\Application\Identity\ActorContext;
use App\Domain\WorkOrders\WorkOrderMaintenanceCost;
use DomainException;

/**
 * Listado de OT finalizadas que explican por qué el margen después de
 * mantenimiento es parcial.
 *
 * El contador de cada camión y el total abren esta pantalla con el mismo
 * período y scope. Nunca se completa un monto faltante con cero: cada fila
 * declara su motivo y enlaza a la OT.
 */
final class ListMaintenanceObservations
{
    public function __construct(private readonly MaintenanceCostReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, MaintenanceObservationFilters $filters): array
    {
        if ($actor->isSuperAdmin()
            || $actor->companyId() === null
            || ! $actor->hasPermission('viajes.ver')
            || ! $actor->hasPermission('viajes.economico.ver')) {
            throw new DomainException('No tenés permiso para revisar los costos de mantenimiento del resultado de viajes.');
        }

        $companyId = (int) $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        $rows = $branchIds === []
            ? []
            : $this->readModel->orders(
                $companyId,
                $branchIds,
                $filters->from,
                $filters->to,
                null,
                $filters->branchId,
                $filters->equipmentId,
            );

        $costs = array_map(
            static fn (array $row): WorkOrderMaintenanceCost => WorkOrderMaintenanceCost::fromRow($row),
            $rows,
        );
        $counts = [
            'missing_amount' => count(array_filter($costs, static fn (WorkOrderMaintenanceCost $cost): bool => $cost->ambiguousZero)),
            'missing_conversion' => count(array_filter($costs, static fn (WorkOrderMaintenanceCost $cost): bool => $cost->missingConversion)),
            'missing_parts' => count(array_filter(
                $costs,
                static fn (WorkOrderMaintenanceCost $cost): bool => $cost->hasAmount() && ! $cost->hasPartsBreakdown(),
            )),
        ];

        $filtered = array_values(array_filter(
            $costs,
            fn (WorkOrderMaintenanceCost $cost): bool => $this->matchesReason($cost, $filters),
        ));
        usort($filtered, static function (WorkOrderMaintenanceCost $a, WorkOrderMaintenanceCost $b): int {
            $date = strcmp((string) $b->completedAt, (string) $a->completedAt);

            return $date !== 0 ? $date : ($b->orderId <=> $a->orderId);
        });

        $canOpenOrders = $actor->hasPermission('ordenes.ver');
        $items = array_map(
            fn (WorkOrderMaintenanceCost $cost): array => $this->item($cost, $filters, $canOpenOrders),
            $filtered,
        );

        return [
            'filters' => $filters->toArray(),
            'counts' => $counts,
            'items' => $items,
            'total' => count($items),
            'can' => ['openOrders' => $canOpenOrders],
            'notes' => [
                'zero' => 'El cierre de OT guarda 0 cuando no se informa el costo. Un cero no confirma que el trabajo haya sido gratuito: se muestra como «Sin monto / revisar».',
                'currency' => 'Las OT en moneda extranjera sin importe histórico congelado en ARS no se convierten con la cotización actual. Se informan aparte y no se suman al margen.',
                'parts' => 'Con «Incluir repuestos» desactivado, solo se restan los repuestos con desglose verificable. Si la OT no lo tiene, se mantiene el total documentado y el resultado queda parcial.',
            ],
            'links' => [
                'index' => $this->resultUrl($filters),
                'portal' => base_url('inicio'),
            ],
        ];
    }

    private function matchesReason(WorkOrderMaintenanceCost $cost, MaintenanceObservationFilters $filters): bool
    {
        return match ($filters->reason) {
            'sin_monto' => $cost->ambiguousZero,
            'sin_conversion' => $cost->missingConversion,
            'sin_desglose' => ! $filters->includeParts && $cost->hasAmount() && ! $cost->hasPartsBreakdown(),
            default => $cost->ambiguousZero
                || $cost->missingConversion
                || (! $filters->includeParts && $cost->hasAmount() && ! $cost->hasPartsBreakdown()),
        };
    }

    /** @return array<string,mixed> */
    private function item(WorkOrderMaintenanceCost $cost, MaintenanceObservationFilters $filters, bool $canOpenOrders): array
    {
        $reason = $cost->ambiguousZero
            ? 'sin_monto'
            : ($cost->missingConversion
                ? 'sin_conversion'
                : 'sin_desglose');
        $label = match ($reason) {
            'sin_monto' => 'Sin monto / revisar',
            'sin_conversion' => 'Moneda extranjera sin conversión histórica a ARS',
            default => 'Sin desglose de repuestos para separar el importe',
        };

        return [
            'id' => $cost->orderId,
            'number' => $cost->number,
            'equipment' => $cost->equipmentLabel,
            'equipment_id' => $cost->equipmentId,
            'finished_at' => $cost->completedAt,
            'origin' => $cost->origin,
            'origin_label' => match ($cost->origin) {
                'PREVENTIVO' => 'Preventivo',
                'CORRECTIVO' => 'Correctivo',
                default => $cost->origin !== '' ? $cost->origin : 'Sin origen',
            },
            'reason' => $reason,
            'reason_label' => $label,
            'amount_ars' => $cost->amountArs,
            'currency' => $cost->currency,
            'original_amount' => $cost->originalAmount,
            'url' => $canOpenOrders ? base_url('mantenimiento/ordenes/' . $cost->orderId . '/imprimir') : null,
            'list_url' => base_url('mantenimiento/ordenes') . '?q=' . rawurlencode($cost->number),
            'include_parts' => $filters->includeParts,
        ];
    }

    private function resultUrl(MaintenanceObservationFilters $filters): string
    {
        $query = array_filter([
            'desde' => $filters->from,
            'hasta' => $filters->to,
            'sucursal' => $filters->branchId,
            'equipo' => $filters->equipmentId,
            'incluir_repuestos' => $filters->includeParts ? null : '0',
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return base_url('gerencial/viajes') . '?' . http_build_query($query);
    }
}
