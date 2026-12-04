<?php

declare(strict_types=1);

use App\Domain\Measurement\ReadingAttention;
use App\Domain\Measurement\ReadingAttentionPolicy;
use PHPUnit\Framework\TestCase;

final class ReadingAttentionPolicyTest extends TestCase
{
    private ReadingAttentionPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new ReadingAttentionPolicy();
    }

    public function testTypeWithoutControlledDimensionsIsOutsideReadingControl(): void
    {
        self::assertNull($this->policy->evaluate(false, false, null, null, $this->today()));
    }

    public function testKmOnlyWithoutReadingIsReportedOnlyAsKm(): void
    {
        $result = $this->policy->evaluate(true, false, null, null, $this->today());

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::SIN_LECTURA, $result->status);
        self::assertSame(ReadingAttention::KM, $result->dimension);
        self::assertSame('Nunca registró km', $result->detail());
    }

    public function testHoursOnlyWithoutReadingIsReportedOnlyAsHours(): void
    {
        $result = $this->policy->evaluate(false, true, null, null, $this->today());

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::HORAS, $result->dimension);
        self::assertSame('Nunca registró horas', $result->detail());
    }

    public function testHoursReadingDoesNotClearAKmOnlyAlert(): void
    {
        $result = $this->policy->evaluate(
            true,
            false,
            null,
            new DateTimeImmutable('2026-08-07 10:00:00'),
            $this->today(),
        );

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::SIN_LECTURA, $result->status);
        self::assertSame('Nunca registró km', $result->detail());
    }

    public function testOldKmReadingIsStaleOnlyForKm(): void
    {
        $result = $this->policy->evaluate(
            true,
            false,
            new DateTimeImmutable('2026-07-31 00:00:00'),
            new DateTimeImmutable('2026-08-07 00:00:00'),
            $this->today(),
        );

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::DESACTUALIZADA, $result->status);
        self::assertSame(ReadingAttention::KM, $result->dimension);
        self::assertSame(8, $result->daysSinceReading);
        self::assertSame('Hace 8 días que no registra km', $result->detail());
    }

    public function testFreshKmReadingDoesNotAlert(): void
    {
        self::assertNull($this->policy->evaluate(
            true,
            false,
            new DateTimeImmutable('2026-08-01 00:00:00'),
            null,
            $this->today(),
        ));
    }

    public function testBothDimensionsRequireBothReadings(): void
    {
        $result = $this->policy->evaluate(
            true,
            true,
            new DateTimeImmutable('2026-08-07 00:00:00'),
            null,
            $this->today(),
        );

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::SIN_LECTURA, $result->status);
        self::assertSame(ReadingAttention::HORAS, $result->dimension);
        self::assertSame('Nunca registró horas', $result->detail());
        self::assertNull($result->lastReadingDate);
    }

    public function testOneStaleDimensionKeepsTheEquipmentInAttention(): void
    {
        $result = $this->policy->evaluate(
            true,
            true,
            new DateTimeImmutable('2026-08-07 00:00:00'),
            new DateTimeImmutable('2026-07-20 00:00:00'),
            $this->today(),
        );

        self::assertNotNull($result);
        self::assertSame(ReadingAttention::DESACTUALIZADA, $result->status);
        self::assertSame(ReadingAttention::HORAS, $result->dimension);
        self::assertSame(19, $result->daysSinceReading);
    }

    public function testBothDimensionsFreshMeansNoAttention(): void
    {
        self::assertNull($this->policy->evaluate(
            true,
            true,
            new DateTimeImmutable('2026-08-07 00:00:00'),
            new DateTimeImmutable('2026-08-01 00:00:00'),
            $this->today(),
        ));
    }

    public function testBoundaryOfSevenDaysIsStillFresh(): void
    {
        self::assertNull($this->policy->evaluate(
            true,
            false,
            new DateTimeImmutable('2026-08-01 00:00:00'),
            null,
            $this->today(),
        ));
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-08-08');
    }
}
