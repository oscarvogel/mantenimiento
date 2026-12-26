<?php

declare(strict_types=1);

namespace App\Application\Trips;

/**
 * Pantalla del viaje sin el resultado de la empresa.
 *
 * Con esa pantalla se liquida al chofer, así que no lleva margen, costo
 * operativo ni costos asignados o sin asignar (decisión del cliente,
 * 02/12/2026). Tampoco el flete de facturación ni la facturación al cliente
 * (26/12/2026): el dato no sale del servidor, no alcanza con ocultarlo. Esos
 * valores están en {@see GetTripCompanyResult} y se cargan con
 * {@see SetTripLegInvoice}.
 */
final class OperationalTripOperatorView
{
    /** Totales que solo interesan a la empresa. */
    public const COMPANY_TOTALS = [
        'assigned_costs_ars', 'unassigned_costs_ars', 'operating_cost_ars',
        'direct_cost_ars', 'margin_ars', 'margin_pct',
        'invoice_ars', 'invoice_complete', 'legs_without_invoice', 'legs_without_amounts',
    ];

    /** Flete de facturación del tramo con su moneda y su cotización. */
    public const INVOICE_LEG_FIELDS = ['flete_facturacion', 'flete_facturacion_ars', 'moneda', 'cotizacion'];

    /** Datos del tramo que solo interesan a la empresa. */
    public const COMPANY_LEG_FIELDS = [
        'assigned_fuel_ars', 'assigned_expenses_ars', 'assigned_costs_ars', 'margin_ars', 'margin_pct',
        ...self::INVOICE_LEG_FIELDS,
        'facturacion', 'puede_facturar', 'motivo_bloqueo', 'cliente_facturacion_id',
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
        $strip = static fn (array $leg): array => array_diff_key(self::withOwnLiquidationCurrency($leg), array_flip(self::COMPANY_LEG_FIELDS))
            + ['tiene_cargas' => isset($legsWithCharges[(int) ($leg['id'] ?? 0)])];
        $detail['legs'] = array_map($strip, $detail['legs'] ?? []);
        $detail['cancelled_legs'] = array_map($strip, $detail['cancelled_legs'] ?? []);
        // El resumen PDF es interno: se descarga desde la pantalla de la empresa.
        // Facturar al cliente también es de la empresa.
        unset(
            $detail['links']['summaryPdf'],
            $detail['links']['billingCreate'],
            $detail['links']['billingBase'],
            $detail['facturacion'],
        );

        return $detail;
    }

    /**
     * Un tramo puede heredar la moneda de facturación para la liquidación: se
     * resuelve antes de quitar la de facturación.
     *
     * @param array<string,mixed> $leg
     * @return array<string,mixed>
     */
    private static function withOwnLiquidationCurrency(array $leg): array
    {
        if (! array_key_exists('moneda', $leg)) {
            return $leg;
        }
        if (trim((string) ($leg['moneda_liquidacion'] ?? '')) === '') {
            $leg['moneda_liquidacion'] = $leg['moneda'];
        }
        $leg['cotizacion_liquidacion'] ??= $leg['cotizacion'] ?? null;

        return $leg;
    }
}
