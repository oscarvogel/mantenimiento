<?php

declare(strict_types=1);

use App\Application\CustomerAccounts\CustomerBalanceTotals;
use PHPUnit\Framework\TestCase;

/** El saldo del cliente es lo formalizado más lo previsto en los viajes (#589). */
final class CustomerBalanceTotalsTest extends TestCase
{
    public function testAddsTheForecastToTheLedgerBalanceKeepingTheBreakdown(): void
    {
        $total = CustomerBalanceTotals::combine(
            ['USD' => ['saldo_original' => 1800.0]],
            2_700_000.0,
            $this->forecast(['USD' => 1000.0, 'ARS' => 500.0], 1_530_500.0),
        );

        self::assertSame(['ARS', 'USD'], array_keys($total['currencies']));
        self::assertSame(1800.0, $total['currencies']['USD']['formalizado']);
        self::assertSame(1000.0, $total['currencies']['USD']['previsto']);
        self::assertSame(2800.0, $total['currencies']['USD']['saldo_original']);
        self::assertSame(500.0, $total['currencies']['ARS']['saldo_original'], 'Una moneda que solo tiene previsto también aparece.');
        self::assertSame(2_700_000.0, $total['formalizado_ars']);
        self::assertSame(1_530_500.0, $total['previsto_ars']);
        self::assertSame(4_230_500.0, $total['ars']);
    }

    public function testAnAdvancePaymentLowersTheTotalEvenIfNotImputed(): void
    {
        // Cobro anticipado USD 300 sin imputar: el libro queda a favor del cliente.
        $total = CustomerBalanceTotals::combine(['USD' => ['saldo_original' => -300.0]], -480_000.0, $this->forecast(['USD' => 1000.0], 1_530_000.0));

        self::assertSame(700.0, $total['currencies']['USD']['saldo_original']);
        self::assertSame(700.0, $total['currencies']['USD']['pendiente']);
        self::assertSame(1_050_000.0, $total['ars']);
    }

    public function testWithoutRateForAForecastThePesosTotalIsNotComplete(): void
    {
        $forecast = ['currencies' => ['BRL' => ['importe' => 3000.0]], 'tramos' => 1, 'ars' => null, 'ars_parcial' => 0.0, 'monedas_sin_cotizacion' => ['BRL']];

        $total = CustomerBalanceTotals::combine(['ARS' => ['saldo_original' => 1000.0]], 1000.0, $forecast);

        self::assertNull($total['ars']);
        self::assertNull($total['previsto_ars']);
        self::assertSame(1000.0, $total['ars_parcial']);
        self::assertSame(['BRL'], $total['monedas_sin_cotizacion']);
        self::assertSame(3000.0, $total['currencies']['BRL']['saldo_original']);
    }

    public function testWithoutForecastTheTotalIsTheLedger(): void
    {
        $total = CustomerBalanceTotals::combine(['ARS' => ['saldo_original' => 1000.0]], 1000.0, []);

        self::assertSame(1000.0, $total['ars']);
        self::assertSame(0.0, $total['previsto_ars']);
        self::assertSame(0.0, $total['currencies']['ARS']['previsto']);
    }

    /**
     * @param array<string,float> $amounts
     * @return array<string,mixed>
     */
    private function forecast(array $amounts, float $ars): array
    {
        $currencies = [];
        foreach ($amounts as $code => $amount) {
            $currencies[$code] = ['moneda' => $code, 'importe' => $amount, 'tramos' => 1];
        }

        return ['currencies' => $currencies, 'tramos' => count($amounts), 'ars' => $ars, 'ars_parcial' => null, 'monedas_sin_cotizacion' => []];
    }
}
