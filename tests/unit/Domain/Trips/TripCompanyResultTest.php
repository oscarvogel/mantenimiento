<?php

declare(strict_types=1);

use App\Domain\Trips\TripCompanyResult;
use PHPUnit\Framework\TestCase;

final class TripCompanyResultTest extends TestCase
{
    public function testComputesCostAndMargin(): void
    {
        $result = TripCompanyResult::fromTotals(1000.0, 100.0, 50.0, 80.0, 20.0, true, 500, 50.0);

        self::assertSame(1000.0, $result->revenue());
        self::assertSame(250.0, $result->cost());
        self::assertSame(750.0, $result->margin());
        self::assertSame(75.0, $result->marginPct());
        self::assertSame(100.0, $result->fuel());
        self::assertSame(50.0, $result->expenses());
        self::assertSame(80.0, $result->commission());
        self::assertSame(20.0, $result->otherEarnings());
        self::assertSame(500, $result->km());
        self::assertSame(50.0, $result->liters());
        self::assertTrue($result->hasResult());
    }

    public function testWithoutInvoiceThereIsNoRevenueOrMargin(): void
    {
        $result = TripCompanyResult::fromTotals(null, 100.0, 50.0, 80.0, 20.0, true, 500, 50.0);

        self::assertNull($result->revenue());
        self::assertSame(250.0, $result->cost());
        self::assertNull($result->margin());
        self::assertNull($result->marginPct());
        self::assertFalse($result->hasResult());
    }

    public function testWithoutCommissionThereIsNoCostOrMargin(): void
    {
        $result = TripCompanyResult::fromTotals(1000.0, 100.0, 50.0, null, 20.0, true, 500, 50.0);

        self::assertSame(1000.0, $result->revenue());
        self::assertNull($result->cost());
        self::assertNull($result->margin());
        self::assertFalse($result->hasResult());
    }

    public function testWithoutLegsThereIsNoMargin(): void
    {
        $result = TripCompanyResult::fromTotals(1000.0, 0.0, 0.0, 0.0, 0.0, false, null, 0.0);

        self::assertSame(0.0, $result->cost());
        self::assertNull($result->margin());
        self::assertNull($result->marginPct());
        self::assertNull($result->km());
    }

    public function testNegativeMarginKeepsItsSign(): void
    {
        $result = TripCompanyResult::fromTotals(1000.0, 900.0, 100.0, 100.0, 0.0, true, 1000, 100.0);

        self::assertSame(-100.0, $result->margin());
        self::assertSame(-10.0, $result->marginPct());
        self::assertTrue($result->hasResult());
    }

    public function testZeroRevenueDoesNotDivideByZero(): void
    {
        $result = TripCompanyResult::fromTotals(0.0, 0.0, 0.0, 0.0, 0.0, true, 10, 0.0);

        self::assertSame(0.0, $result->margin());
        self::assertNull($result->marginPct());
    }
}
