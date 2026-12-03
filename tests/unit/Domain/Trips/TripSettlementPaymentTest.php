<?php

declare(strict_types=1);

use App\Domain\Trips\TripSettlementPayment;
use PHPUnit\Framework\TestCase;

final class TripSettlementPaymentTest extends TestCase
{
    public function testTotalReconcilesWithTheAgreedBreakdown(): void
    {
        // 100.000 comisión + 10.000 haberes + 15.000 gastos del chofer
        // − 20.000 anticipos de sueldo − (−5.000) de caja devuelta de más.
        $payment = new TripSettlementPayment(
            9,
            new DateTimeImmutable('2026-12-03'),
            100_000.0,
            10_000.0,
            15_000.0,
            20_000.0,
            -5_000.0,
        );

        self::assertSame(110_000.0, $payment->total());
        self::assertSame(20_000.0, $payment->advances());
        self::assertSame(-5_000.0, $payment->cash());
    }

    public function testNegativeTotalMeansTheDriverMustReturnMoney(): void
    {
        $payment = new TripSettlementPayment(
            9,
            new DateTimeImmutable('2026-12-03'),
            10_000.0,
            0.0,
            0.0,
            0.0,
            25_000.0,
        );

        self::assertSame(-15_000.0, $payment->total());
    }

    public function testRejectsNegativeAmountsInFavorOfTheDriver(): void
    {
        $this->expectException(DomainException::class);

        new TripSettlementPayment(9, new DateTimeImmutable('2026-12-03'), -1.0, 0.0, 0.0, 0.0, 0.0);
    }

    public function testRejectsNegativeSalaryAdvances(): void
    {
        $this->expectException(DomainException::class);

        new TripSettlementPayment(9, new DateTimeImmutable('2026-12-03'), 0.0, 0.0, 0.0, -1.0, 0.0);
    }

    public function testRejectsAnInvalidDriver(): void
    {
        $this->expectException(DomainException::class);

        new TripSettlementPayment(0, new DateTimeImmutable('2026-12-03'), 0.0, 0.0, 0.0, 0.0, 0.0);
    }
}
