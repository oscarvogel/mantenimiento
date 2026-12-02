<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Domain\Trips\TripKpis;

/**
 * Indicadores del viaje a partir del detalle administrativo de
 * {@see GetOperationalTrip}.
 *
 * Los usan el resumen PDF y la pantalla «Resultado para la empresa»: los dos
 * muestran los mismos km, días, consumo, facturación y costo por km.
 */
final class TripResultKpis
{
    /**
     * @param array<string,mixed> $detail
     * @return array<string,float|int|null>
     */
    public static function fromDetail(array $detail, string $today): array
    {
        $totals = $detail['totals'] ?? [];
        $tons = null;
        foreach ($detail['legs'] ?? [] as $leg) {
            if (($leg['toneladas'] ?? null) !== null) {
                $tons = ($tons ?? 0.0) + (float) $leg['toneladas'];
            }
        }
        $km = $detail['consumption']['km'] ?? null;

        return TripKpis::calculate(
            $km === null ? null : (int) $km,
            (float) ($totals['fuel_liters'] ?? 0),
            (float) ($totals['fuel_amount_ars'] ?? 0),
            ($totals['invoice_ars'] ?? null) === null ? null : (float) $totals['invoice_ars'],
            ($totals['operating_cost_ars'] ?? null) === null ? null : (float) $totals['operating_cost_ars'],
            ($totals['margin_ars'] ?? null) === null ? null : (float) $totals['margin_ars'],
            $tons,
            TripKpis::days(
                $detail['trip']['fecha_salida_real'] ?? null,
                $detail['trip']['fecha_regreso_real'] ?? null,
                $today,
            ),
        );
    }
}
