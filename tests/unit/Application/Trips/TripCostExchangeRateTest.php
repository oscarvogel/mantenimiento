<?php

declare(strict_types=1);

use App\Application\Trips\TripCostExchangeRate;
use PHPUnit\Framework\TestCase;

/**
 * Lectura de la cotización que llega del formulario.
 *
 * El lector solo normaliza y valida el formato. La regla de negocio de cada
 * moneda —incluida la confirmación de la cotización 1— vive en TripMoneyRules.
 */
final class TripCostExchangeRateTest extends TestCase
{
    public function testBlankMeansNoRate(): void
    {
        self::assertNull(TripCostExchangeRate::fromInput(null));
        self::assertNull(TripCostExchangeRate::fromInput(''));
        self::assertNull(TripCostExchangeRate::fromInput('   '));
    }

    public function testReadsCommaAndDotDecimals(): void
    {
        self::assertSame(1500.5, TripCostExchangeRate::fromInput('1500,5'));
        self::assertSame(1500.5, TripCostExchangeRate::fromInput('1500.5'));
        self::assertSame(1500.5, TripCostExchangeRate::fromInput(' 1500,50 '));
    }

    public function testAcceptsNumericValuesAndOne(): void
    {
        self::assertSame(1500.0, TripCostExchangeRate::fromInput(1500));
        self::assertSame(1500.0, TripCostExchangeRate::fromInput(1500.0));
        // La cotización 1 es válida como dato: TripMoneyRules decide si exige
        // confirmación según la moneda.
        self::assertSame(1.0, TripCostExchangeRate::fromInput('1'));
    }

    public function testRejectsTextThatIsNotANumber(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('mayor que cero');

        TripCostExchangeRate::fromInput('mil quinientos');
    }

    public function testRejectsZeroAndNegativeRates(): void
    {
        foreach (['0', '-1', '0,0'] as $value) {
            try {
                TripCostExchangeRate::fromInput($value);
                self::fail('Tenía que rechazar la cotización ' . $value);
            } catch (DomainException $exception) {
                self::assertStringContainsString('mayor que cero', $exception->getMessage());
            }
        }
    }
}
