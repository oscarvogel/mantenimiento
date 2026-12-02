<?php

declare(strict_types=1);

namespace App\Application\Trips;

/**
 * Pantalla del viaje sin el resultado de la empresa.
 *
 * Con esa pantalla se liquida al chofer, así que no lleva margen, costo
 * operativo ni costos asignados o sin asignar (decisión del cliente,
 * 02/12/2026). Esos valores están en {@see GetTripCompanyResult}.
 *
 * Sí se quedan los datos que se cargan desde la pantalla: el flete de
 * facturación del tramo y el importe de cada carga de combustible.
 */
final class OperationalTripOperatorView
{
    /** Totales que solo interesan a la empresa. */
    public const COMPANY_TOTALS = [
        'assigned_costs_ars', 'unassigned_costs_ars', 'operating_cost_ars',
        'direct_cost_ars', 'margin_ars', 'margin_pct',
    ];

    /** Datos del tramo que solo interesan a la empresa. */
    public const COMPANY_LEG_FIELDS = [
        'assigned_fuel_ars', 'assigned_expenses_ars', 'assigned_costs_ars', 'margin_ars', 'margin_pct',
    ];

    /**
     * @param array<string,mixed> $detail Detalle administrativo de GetOperationalTrip.
     * @return array<string,mixed>
     */
    public static function fromDetail(array $detail): array
    {
        $detail['totals'] = array_diff_key($detail['totals'] ?? [], array_flip(self::COMPANY_TOTALS));
        // Para anular un tramo alcanza con saber si tiene cargas imputadas; el
        // importe de esas cargas es un costo de la empresa y no viaja.
        $legsWithCharges = [];
        foreach ([...($detail['fuel'] ?? []), ...($detail['expenses'] ?? [])] as $row) {
            if (($row['tramo_id'] ?? null) !== null) {
                $legsWithCharges[(int) $row['tramo_id']] = true;
            }
        }
        $strip = static fn (array $leg): array => array_diff_key($leg, array_flip(self::COMPANY_LEG_FIELDS))
            + ['tiene_cargas' => isset($legsWithCharges[(int) ($leg['id'] ?? 0)])];
        $detail['legs'] = array_map($strip, $detail['legs'] ?? []);
        $detail['cancelled_legs'] = array_map($strip, $detail['cancelled_legs'] ?? []);
        // El resumen PDF es interno: se descarga desde la pantalla de la empresa.
        unset($detail['links']['summaryPdf']);

        return $detail;
    }
}
