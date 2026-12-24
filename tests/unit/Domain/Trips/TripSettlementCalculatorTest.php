<?php

declare(strict_types=1);

use App\Domain\Trips\TripSettlement;
use App\Domain\Trips\TripSettlementCalculator;
use PHPUnit\Framework\TestCase;

final class TripSettlementCalculatorTest extends TestCase
{
    public function testResolvesPercentageByTripMasterCompanyDefaultAndItsOrigin(): void
    {
        $legs = [$this->leg(1, 1_000_000.0)];

        $fromTrip = $this->calculate(
            drivers: [$this->driver(9, 15.0, 10.0)],
            companyDefault: 8.0,
            legs: $legs,
        );
        self::assertSame(15.0, $fromTrip->percentage());
        self::assertSame('VIAJE', $fromTrip->percentageSource());
        self::assertSame(9, $fromTrip->driverId());
        self::assertSame('Pérez, Juan', $fromTrip->driverLabel());

        $fromMaster = $this->calculate(
            drivers: [$this->driver(9, null, 12.0)],
            companyDefault: 8.0,
            legs: $legs,
        );
        self::assertSame(12.0, $fromMaster->percentage());
        self::assertSame('MAESTRO', $fromMaster->percentageSource());

        $fromCompany = $this->calculate(
            drivers: [$this->driver(9, null, null)],
            companyDefault: 8.0,
            legs: $legs,
        );
        self::assertSame(8.0, $fromCompany->percentage());
        self::assertSame('EMPRESA', $fromCompany->percentageSource());
    }

    public function testWithoutAnyPercentageReturnsReasonAndNoSettlement(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, null, null)],
            companyDefault: null,
            legs: [$this->leg(1, 1_000_000.0)],
        );

        self::assertFalse($result->isCalculable());
        self::assertNull($result->settlement());
        self::assertNull($result->percentage());
        self::assertNull($result->percentageSource());
        self::assertSame(TripSettlementCalculator::REASON_MISSING_PERCENTAGE, $result->unavailableReason());
        self::assertNull($result->totalCommission());
    }

    public function testMultipleDriversCannotBeSettledAndEarningsAreNotFiltered(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 14.0, null), $this->driver(10, 14.0, null)],
            companyDefault: null,
            legs: [$this->leg(1, 1_000_000.0)],
            otherEarnings: [
                ['empleado_id' => 9, 'importe_ars' => 10_000.0],
                ['empleado_id' => 10, 'importe_ars' => 5_000.0],
            ],
        );

        self::assertFalse($result->isCalculable());
        self::assertNull($result->percentage());
        self::assertNull($result->driverId());
        self::assertSame(TripSettlementCalculator::REASON_MULTIPLE_DRIVERS, $result->unavailableReason());
        self::assertSame(15_000.0, $result->otherEarningsAmount());
    }

    public function testMissingLiquidationBasisReturnsReasonButStillCalculatesPerLegCommission(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 10.0, null)],
            companyDefault: null,
            legs: [
                $this->leg(1, 1_000_000.0),
                $this->leg(2, null),
            ],
        );

        self::assertFalse($result->isCalculable());
        self::assertSame(TripSettlementCalculator::REASON_MISSING_BASIS, $result->unavailableReason());
        self::assertNull($result->totalCommission());
        self::assertSame(100_000.0, $result->legCommission(1));
        self::assertNull($result->legCommission(2));
    }

    public function testCommissionIsRoundedPerLegAndThenSummed(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 14.0, null)],
            legs: [$this->leg(1, 333.33), $this->leg(2, 333.33)],
        );

        // 333,33 × 14% = 46,6662 -> 46,67 por tramo; la suma redondeada da 93,34.
        self::assertSame(46.67, $result->legCommission(1));
        self::assertSame(46.67, $result->legCommission(2));
        self::assertSame(93.34, $result->totalCommission());
        self::assertSame(93.34, $result->settlement()?->commission());
    }

    public function testOtherEarningsAreFilteredForTheOnlyDriver(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 10.0, null)],
            legs: [$this->leg(1, 1_000_000.0)],
            otherEarnings: [
                ['empleado_id' => 9, 'importe_ars' => 20_000.0],
                ['empleado_id' => 10, 'importe_ars' => 99_000.0],
            ],
        );

        self::assertSame(20_000.0, $result->otherEarningsAmount());
        self::assertSame(20_000.0, $result->settlement()?->otherEarnings());
    }

    public function testExpenseWithoutPaidByFallsBackToPaidFromCash(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 10.0, null)],
            legs: [$this->leg(1, 1_000_000.0)],
            expenses: [
                ['importe_ars' => 30_000.0, 'pagado_por' => null, 'pagado_de_caja' => true],
                ['importe_ars' => 15_000.0, 'pagado_por' => null, 'pagado_de_caja' => false],
                ['importe_ars' => 5_000.0, 'pagado_por' => 'CHOFER', 'pagado_de_caja' => true],
                ['importe_ars' => 7_000.0, 'pagado_por' => 'EMPRESA', 'pagado_de_caja' => false],
            ],
        );

        $settlement = $result->settlement();
        self::assertNotNull($settlement);
        self::assertSame(5_000.0, $settlement->driverExpenses());
        self::assertSame(30_000.0, $settlement->cashExpenses());
    }

    public function testWithdrawalCountsInsideDeliveredAndIsReportedAsAdvance(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 10.0, null)],
            legs: [$this->leg(1, 1_000_000.0)],
            expenses: [['importe_ars' => 30_000.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true]],
            cashMovements: [
                ['tipo' => 'CAJA_INICIAL', 'importe_ars' => 100_000.0],
                ['tipo' => 'ANTICIPO', 'importe_ars' => 20_000.0],
                ['tipo' => 'RETIRO', 'importe_ars' => 40_000.0],
                ['tipo' => 'DEVOLUCION', 'importe_ars' => 5_000.0],
            ],
        );

        $settlement = $result->settlement();
        self::assertNotNull($settlement);
        self::assertSame(160_000.0, $settlement->advances(), 'Lo entregado incluye el RETIRO.');
        self::assertSame(5_000.0, $settlement->returns());
        self::assertSame(40_000.0, $result->advances());
        // Caja del viaje: entregado sin RETIRO (120.000) - devuelto (5.000) - caja (30.000) = 85.000.
        self::assertSame(85_000.0, $result->cash());
        self::assertSame(-125_000.0, $settlement->accountBalance());
    }

    public function testNegativeTripCashIsAFavorOfTheDriver(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 10.0, null)],
            legs: [$this->leg(1, 1_000_000.0)],
            expenses: [['importe_ars' => 120_000.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true]],
            cashMovements: [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 50_000.0]],
        );

        self::assertSame(-70_000.0, $result->cash());
    }

    public function testTripWithoutLegsHasZeroCommissionWhenPercentageExists(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 12.0, null)],
            legs: [],
            otherEarnings: [['empleado_id' => 9, 'importe_ars' => 1_500.0]],
        );

        self::assertTrue($result->isCalculable());
        self::assertSame(0.0, $result->totalCommission());
        $settlement = $result->settlement();
        self::assertNotNull($settlement);
        self::assertSame(0.0, $settlement->commission());
        self::assertSame(1_500.0, $settlement->total());
    }

    public function testSettlementTotalReconcilesWithItsBreakdown(): void
    {
        $result = $this->calculate(
            drivers: [$this->driver(9, 14.0, null)],
            legs: [$this->leg(1, 5_100_000.0)],
            expenses: [
                ['importe_ars' => 15_000.0, 'pagado_por' => 'CHOFER', 'pagado_de_caja' => false],
                ['importe_ars' => 30_000.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true],
            ],
            cashMovements: [
                ['tipo' => 'CAJA_INICIAL', 'importe_ars' => 200_000.0],
                ['tipo' => 'RETIRO', 'importe_ars' => 100_000.0],
                ['tipo' => 'DEVOLUCION', 'importe_ars' => 5_000.0],
            ],
            otherEarnings: [['empleado_id' => 9, 'importe_ars' => 20_000.0]],
        );

        $settlement = $result->settlement();
        self::assertInstanceOf(TripSettlement::class, $settlement);
        self::assertSame(714_000.0, $settlement->commission());
        self::assertSame(20_000.0, $settlement->otherEarnings());
        self::assertSame(15_000.0, $settlement->driverExpenses());
        self::assertSame(484_000.0, $settlement->total());

        // Renglones: +comisión +haberes +gastos chofer -RETIRO -caja (entregado sin RETIRO - devuelto - caja).
        $cash = (200_000.0 - 5_000.0 - 30_000.0);
        self::assertSame(165_000.0, $cash);
        $lineSum = $settlement->commission()
            + $settlement->otherEarnings()
            + $settlement->driverExpenses()
            - $result->advances()
            - $cash;
        self::assertSame($settlement->total(), round($lineSum, 2));
    }

    public function testZeroDriversIsNotCalculable(): void
    {
        $result = $this->calculate(drivers: [], legs: [$this->leg(1, 100.0)]);

        self::assertFalse($result->isCalculable());
        self::assertSame(TripSettlementCalculator::REASON_MISSING_PERCENTAGE, $result->unavailableReason());
    }

    /**
     * @param list<array<string,mixed>> $drivers
     * @param list<array<string,mixed>> $legs
     * @param list<array<string,mixed>> $expenses
     * @param list<array<string,mixed>> $cashMovements
     * @param list<array<string,mixed>> $otherEarnings
     */
    private function calculate(
        array $drivers,
        ?float $companyDefault = null,
        array $legs = [],
        array $expenses = [],
        array $cashMovements = [],
        array $otherEarnings = [],
    ): \App\Domain\Trips\TripSettlementCalculation {
        return TripSettlementCalculator::calculate($drivers, $companyDefault, $legs, $expenses, $cashMovements, $otherEarnings);
    }

    /** @return array<string,mixed> */
    private function driver(int $id, ?float $tripPercentage, ?float $masterPercentage): array
    {
        return [
            'empleado_id' => $id,
            'porcentaje_liquidacion' => $tripPercentage,
            'master_percentage' => $masterPercentage,
            'label' => $id === 9 ? 'Pérez, Juan' : 'Gómez, Ana',
        ];
    }

    /** @return array<string,mixed> */
    private function leg(int $id, ?float $liquidationArs): array
    {
        return ['id' => $id, 'flete_liquidacion_ars' => $liquidationArs];
    }
}
