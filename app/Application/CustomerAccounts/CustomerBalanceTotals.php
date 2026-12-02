<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

/**
 * Saldo del cliente con lo cargado en los viajes (#589).
 *
 * El saldo que se consulta es lo formalizado (el libro) más la deuda prevista
 * de los tramos que todavía no se formalizaron. Cambiar el flete de un tramo
 * cambia este saldo sin agregar asientos: el libro sigue teniendo solo hechos
 * definitivos. Siempre se muestra el desglose, para que nadie confunda lo
 * exigible con lo previsto.
 *
 * Si algún previsto en otra moneda no tiene cotización, el consolidado en pesos
 * no se informa como completo: nunca se suma un cero en su lugar.
 */
final class CustomerBalanceTotals
{
    /**
     * @param array<string,array<string,mixed>> $balances saldo del libro por moneda (`saldo_original`)
     * @param array<string,mixed> $forecast resumen del previsto (`currencies`, `ars`, `ars_parcial`, `monedas_sin_cotizacion`)
     * @return array<string,mixed>
     */
    public static function combine(array $balances, float $ledgerArs, array $forecast): array
    {
        $codes = array_unique([...array_keys($balances), ...array_keys((array) ($forecast['currencies'] ?? []))]);
        sort($codes);

        $currencies = [];
        foreach ($codes as $code) {
            $formalized = round((float) ($balances[$code]['saldo_original'] ?? 0), 4);
            $forecasted = round((float) ($forecast['currencies'][$code]['importe'] ?? 0), 4);
            $total = round($formalized + $forecasted, 4);
            $currencies[$code] = [
                'moneda' => (string) $code,
                'formalizado' => $formalized,
                'previsto' => $forecasted,
                'saldo_original' => $total,
                'pendiente' => $total > 0 ? $total : 0.0,
                'a_favor' => $total < 0 ? round(-$total, 4) : 0.0,
            ];
        }

        $forecastArs = $forecast['ars'] ?? null;
        $complete = (int) ($forecast['tramos'] ?? 0) === 0 || $forecastArs !== null;
        $partialForecast = (float) ($forecastArs ?? $forecast['ars_parcial'] ?? 0);

        return [
            'currencies' => $currencies,
            'formalizado_ars' => round($ledgerArs, 2),
            'previsto_ars' => $complete ? round((float) ($forecastArs ?? 0), 2) : null,
            'ars' => $complete ? round($ledgerArs + (float) ($forecastArs ?? 0), 2) : null,
            'ars_parcial' => $complete ? null : round($ledgerArs + $partialForecast, 2),
            'monedas_sin_cotizacion' => array_values((array) ($forecast['monedas_sin_cotizacion'] ?? [])),
        ];
    }
}
