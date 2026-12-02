<?php

declare(strict_types=1);

use App\Domain\CustomerAccounts\BillableLeg;
use App\Domain\CustomerAccounts\ForecastChange;
use App\Domain\CustomerAccounts\ForecastEligibility;
use App\Domain\CustomerAccounts\LegForecast;
use PHPUnit\Framework\TestCase;

/** Reglas de la deuda prevista (#589) que no dependen de base ni framework. */
final class LegForecastTest extends TestCase
{
    public function testLegWithCustomerAndFreightForecastsDebtInItsOriginalCurrency(): void
    {
        $forecast = $this->eligibility($this->leg(amount: 2800.0, currency: 'USD', rate: 1530.0))->forecast();

        self::assertNotNull($forecast);
        self::assertSame('USD', $forecast->currency());
        self::assertSame(280_000, $forecast->amountMinor());
        self::assertSame(1_530_000_000, $forecast->rateMicros());
        self::assertSame(428_400_000, $forecast->arsMinor());
        self::assertSame('TRAMO:9', $forecast->activeKey());
    }

    public function testPesosNeedNoRate(): void
    {
        $forecast = $this->eligibility($this->leg(amount: 150000.5, currency: 'ARS', rate: null))->forecast();

        self::assertNotNull($forecast);
        self::assertSame(15_000_050, $forecast->amountMinor());
        self::assertSame(15_000_050, $forecast->arsMinor());
    }

    public function testForeignCurrencyWithoutRateKeepsTheDebtButDoesNotInventPesos(): void
    {
        $forecast = $this->eligibility($this->leg(amount: 1000.0, currency: 'BRL', rate: null))->forecast();

        self::assertNotNull($forecast);
        self::assertSame(100_000, $forecast->amountMinor());
        self::assertNull($forecast->rateMicros());
        self::assertNull($forecast->arsMinor());
    }

    public function testLegWithCustomerButNoFreightIsPendingValuationNotZeroDebt(): void
    {
        foreach ([null, 0.0] as $amount) {
            $eligibility = $this->eligibility($this->leg(amount: $amount));

            self::assertNull($eligibility->forecast());
            self::assertSame(ForecastEligibility::SIN_VALORIZAR, $eligibility->reason());
        }
    }

    /** @return iterable<string,array{0:?BillableLeg,1:bool,2:bool,3:bool,4:string}> */
    public static function withoutForecast(): iterable
    {
        $leg = new BillableLeg(9, 4, 2, 7, false, 100.0, 'ARS', null, 100.0);

        yield 'tramo anulado' => [null, false, false, false, ForecastEligibility::TRAMO_ANULADO];
        yield 'viaje cancelado' => [new BillableLeg(9, 4, 2, 7, false, 100.0, 'ARS', null, 100.0, true), false, false, false, ForecastEligibility::VIAJE_CANCELADO];
        yield 'formalizado' => [$leg, true, false, false, ForecastEligibility::FORMALIZADO];
        yield 'no cobrable' => [$leg, false, true, false, ForecastEligibility::NO_COBRABLE];
        yield 'exceptuado' => [$leg, false, false, true, ForecastEligibility::EXCEPTUADO];
        yield 'sin cliente' => [new BillableLeg(9, 4, 2, null, false, 100.0, 'ARS', null, 100.0), false, false, false, ForecastEligibility::SIN_CLIENTE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withoutForecast')]
    public function testLegStopsForecastingDebtForAnExplicitReason(?BillableLeg $leg, bool $charged, bool $nonCollectible, bool $excepted, string $reason): void
    {
        $eligibility = ForecastEligibility::evaluate($leg, $charged, $nonCollectible, $excepted);

        self::assertNull($eligibility->forecast());
        self::assertSame($reason, $eligibility->reason());
        self::assertArrayHasKey($reason, ForecastEligibility::LABELS);
    }

    public function testRepeatingTheSameEvaluationIsIdempotent(): void
    {
        $eligibility = $this->eligibility($this->leg());
        $current = $eligibility->forecast();

        self::assertSame(ForecastChange::CREATE, $eligibility->changeFrom(null));
        self::assertSame(ForecastChange::KEEP, $eligibility->changeFrom($current));
        self::assertSame(ForecastChange::NONE, $this->eligibility(null)->changeFrom(null));
    }

    public function testChangingAmountCurrencyCustomerOrRateReplacesTheForecast(): void
    {
        $current = $this->eligibility($this->leg())->forecast();

        foreach ([
            $this->leg(amount: 2900.0),
            $this->leg(currency: 'BRL'),
            $this->leg(customerId: 8),
            $this->leg(rate: 1600.0),
        ] as $changed) {
            self::assertSame(ForecastChange::REPLACE, $this->eligibility($changed)->changeFrom($current));
        }
    }

    public function testLosingTheForecastCancelsTheCurrentOne(): void
    {
        $current = $this->eligibility($this->leg())->forecast();

        self::assertSame(ForecastChange::CANCEL, ForecastEligibility::evaluate($this->leg(), true, false, false)->changeFrom($current));
        self::assertSame(ForecastChange::CANCEL, $this->eligibility($this->leg(amount: null))->changeFrom($current));
    }

    public function testRestoredForecastComparesEqualToTheOneItWasSavedFrom(): void
    {
        $original = $this->eligibility($this->leg())->forecast();
        $restored = LegForecast::restore(9, 4, 2, 7, 'usd', 280_000, 1_530_000_000, 428_400_000);

        self::assertTrue($restored->sameTermsAs($original));
    }

    private function eligibility(?BillableLeg $leg): ForecastEligibility
    {
        return ForecastEligibility::evaluate($leg, false, false, false);
    }

    private function leg(?float $amount = 2800.0, string $currency = 'USD', ?float $rate = 1530.0, ?int $customerId = 7): BillableLeg
    {
        return new BillableLeg(9, 4, 2, $customerId, false, $amount, $currency, $rate, null);
    }
}
