<?php

declare(strict_types=1);

namespace App\Domain\WorkOrders;

/**
 * Agrega costos de OT para un camión, un período o un total gerencial.
 *
 * El resultado distingue siempre tres cosas que no son lo mismo:
 * - costo valorizado (importe ARS verificable);
 * - OT sin monto / revisar (cero ambiguo);
 * - OT con moneda original pero sin conversión histórica a ARS.
 *
 * Cuando no hay ningún importe valorizable el costo es `null`, nunca `0.0`.
 * Un grupo sin OT en el período sí es un cero real: no hubo mantenimiento.
 */
final class MaintenanceCostSummary
{
    /**
     * @param list<WorkOrderMaintenanceCost> $costs
     * @return array<string,mixed>
     */
    public static function aggregate(array $costs, bool $includeParts): array
    {
        $orders = count($costs);
        $withAmount = 0;
        $withoutAmount = 0;
        $withoutConversion = 0;
        $withoutPartsBreakdown = 0;
        $fullCost = 0.0;
        $selectedCost = 0.0;
        $partsIdentified = 0.0;
        $preventiveCost = 0.0;
        $correctiveCost = 0.0;
        $otherOriginCost = 0.0;

        foreach ($costs as $cost) {
            if (! $cost->hasAmount()) {
                if ($cost->ambiguousZero) {
                    $withoutAmount++;
                } else {
                    $withoutConversion++;
                }
                continue;
            }

            $withAmount++;
            $fullCost += $cost->amountArs;
            if ($cost->hasPartsBreakdown()) {
                $partsIdentified += (float) $cost->partsArs;
            }

            $selectedForCost = $cost->amountArs;
            if (! $includeParts) {
                if ($cost->canExcludeParts()) {
                    $selectedForCost = (float) $cost->amountWithoutPartsArs;
                } else {
                    // No se puede separar el repuesto con una regla verificable.
                    // No se estima: se mantiene el total documentado y el
                    // resultado se marca parcial.
                    $withoutPartsBreakdown++;
                }
            }

            $selectedCost += $selectedForCost;
            if ($cost->isPreventive()) {
                $preventiveCost += $selectedForCost;
            } elseif (str_contains($cost->origin, 'CORRECTIVO')) {
                $correctiveCost += $selectedForCost;
            } else {
                $otherOriginCost += $selectedForCost;
            }
        }

        $hasValuedCost = $withAmount > 0;
        $cost = $orders === 0
            ? 0.0
            : ($hasValuedCost ? round($selectedCost, 2) : null);
        $costIncludingParts = $orders === 0
            ? 0.0
            : ($hasValuedCost ? round($fullCost, 2) : null);

        $reasons = [];
        if ($withoutAmount > 0) {
            $reasons[] = [
                'key' => 'SIN_MONTO',
                'label' => $withoutAmount . ' OT sin monto / revisar',
                'count' => $withoutAmount,
            ];
        }
        if ($withoutConversion > 0) {
            $reasons[] = [
                'key' => 'SIN_CONVERSION',
                'label' => $withoutConversion . ' OT en moneda extranjera sin conversión histórica a ARS',
                'count' => $withoutConversion,
            ];
        }
        if (! $includeParts && $withoutPartsBreakdown > 0) {
            $reasons[] = [
                'key' => 'SIN_DESGLOSE',
                'label' => $withoutPartsBreakdown . ' OT sin desglose de repuestos: se mantuvo el total documentado',
                'count' => $withoutPartsBreakdown,
            ];
        }

        return [
            'orders' => $orders,
            'orders_with_amount' => $withAmount,
            'orders_without_amount' => $withoutAmount,
            'orders_without_conversion' => $withoutConversion,
            'orders_without_parts_breakdown' => $withoutPartsBreakdown,
            'cost' => $cost,
            'cost_including_parts' => $costIncludingParts,
            'parts_identified' => $orders === 0 ? 0.0 : round($partsIdentified, 2),
            'preventive_cost' => $orders === 0 ? 0.0 : ($hasValuedCost ? round($preventiveCost, 2) : null),
            'corrective_cost' => $orders === 0 ? 0.0 : ($hasValuedCost ? round($correctiveCost, 2) : null),
            'other_origin_cost' => $orders === 0 ? 0.0 : ($hasValuedCost ? round($otherOriginCost, 2) : null),
            'has_valued_cost' => $hasValuedCost,
            'all_without_amount' => $orders > 0 && ! $hasValuedCost,
            'is_partial' => $withoutAmount > 0 || $withoutConversion > 0 || (! $includeParts && $withoutPartsBreakdown > 0),
            'included_parts' => $includeParts,
            'reasons' => $reasons,
        ];
    }
}
