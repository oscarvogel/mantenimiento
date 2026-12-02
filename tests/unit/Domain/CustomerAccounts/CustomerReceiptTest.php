<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\CustomerAccounts;

use App\Domain\CustomerAccounts\CustomerReceipt;
use App\Domain\CustomerAccounts\FrozenExchangeRate;
use App\Domain\CustomerAccounts\Money;
use App\Domain\CustomerAccounts\PaymentInstrument;
use App\Domain\CustomerAccounts\ReceiptImputation;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class CustomerReceiptTest extends TestCase
{
    public function testDraftKeepsEachCurrencyAndAnInformativeTotalInPesos(): void
    {
        $receipt = CustomerReceipt::draft(
            5, 2, 4, 'R',
            new DateTimeImmutable('2026-11-20'),
            new DateTimeImmutable('2026-11-20'),
            'Cobranza combinada',
            [$this->cash('500'), $this->cash('1000', 'USD', 1500)],
            [new ReceiptImputation(31, 'USD', Money::toMinor('1000'))],
            new DateTimeImmutable('2026-11-25'),
        );

        self::assertSame(CustomerReceipt::DRAFT, $receipt->status());
        self::assertSame('Borrador', $receipt->displayNumber());
        self::assertSame(1_500_500.0, $receipt->total());
        self::assertSame(['ARS' => 50_000, 'USD' => 100_000], $receipt->totalsByCurrency());
        self::assertSame(['USD' => 100_000], $receipt->imputationsByCurrency());
    }

    public function testPhysicalChequeCreditsOnConfirmationButECheqWaitsForAcceptance(): void
    {
        $receipt = $this->draft([$this->cash('500'), $this->cheque('1500'), $this->cheque('300', PaymentInstrument::E_CHEQ)], []);

        self::assertSame(2_300.0, $receipt->total());
        self::assertSame(2_000.0, $receipt->creditableOnConfirmation());
        self::assertEquals(300.0, $receipt->pendingAccreditationMinor() / 100);
    }

    public function testImputationsCannotExceedWhatTheReceiptCollectsInThatCurrency(): void
    {
        try {
            $this->draft([$this->cash('500')], [new ReceiptImputation(31, 'ARS', Money::toMinor('600'))]);
            self::fail('Lo imputado en pesos supera lo cobrado en pesos.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('supera lo que el recibo cobra', $exception->getMessage());
        }

        $this->expectExceptionMessage('no se compensan monedas distintas');
        $this->draft([$this->cash('5000000')], [new ReceiptImputation(31, 'USD', Money::toMinor('100'))]);
    }

    public function testConfirmConsumesNumberAndAnnulKeepsTheOriginal(): void
    {
        $receipt = $this->draft([$this->cash('500')], [new ReceiptImputation(31, 'ARS', Money::toMinor('500'))]);

        $receipt->confirm(7, new DateTimeImmutable('2026-11-25 10:00:00'), 1);
        self::assertSame(CustomerReceipt::CONFIRMED, $receipt->status());
        self::assertSame('R-000007', $receipt->displayNumber());
        self::assertNotNull($receipt->confirmedAt());

        $receipt->annul('El cliente devolvió el pago', new DateTimeImmutable('2026-11-25 11:00:00'), 1);
        self::assertSame(CustomerReceipt::CANCELLED, $receipt->status());
        self::assertSame('El cliente devolvió el pago', $receipt->cancelReason());

        $this->expectExceptionMessage('ya está anulado');
        $receipt->annul('Segundo intento inválido', new DateTimeImmutable('2026-11-25 12:00:00'), 1);
    }

    public function testDraftCannotBeAnnulledAndFutureDatesAreRejected(): void
    {
        $receipt = $this->draft([$this->cash('500')], []);
        try {
            $receipt->annul('No corresponde anular un borrador', new DateTimeImmutable('2026-11-25'), 1);
            self::fail('Un borrador se descarta, no se anula.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('borrador', $exception->getMessage());
        }

        $this->expectExceptionMessage('no puede ser futura');
        CustomerReceipt::draft(
            5, 2, 4, 'R',
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-12-01'),
            null,
            [$this->cash('500')],
            [],
            new DateTimeImmutable('2026-11-25'),
        );
    }

    /** @param list<PaymentInstrument> $instruments @param list<ReceiptImputation> $imputations */
    private function draft(array $instruments, array $imputations): CustomerReceipt
    {
        return CustomerReceipt::draft(
            5, 2, 4, 'R',
            new DateTimeImmutable('2026-11-20'),
            new DateTimeImmutable('2026-11-20'),
            null,
            $instruments,
            $imputations,
            new DateTimeImmutable('2026-11-25'),
        );
    }

    private function cash(string $amount, string $currency = 'ARS', float $rate = 1): PaymentInstrument
    {
        return PaymentInstrument::cash($this->rate($currency, $rate), Money::toMinor($amount));
    }

    private function cheque(string $amount, string $kind = PaymentInstrument::CHEQUE): PaymentInstrument
    {
        return PaymentInstrument::cheque(
            $kind,
            $this->rate('ARS', 1),
            Money::toMinor($amount),
            'Banco Galicia',
            '000123',
            'Grupo Pluma',
            null,
            new DateTimeImmutable('2026-11-01'),
            new DateTimeImmutable('2026-12-01'),
            new DateTimeImmutable('2026-11-20'),
        );
    }

    private function rate(string $currency, float $rate): FrozenExchangeRate
    {
        return new FrozenExchangeRate($currency, $rate, new DateTimeImmutable('2026-11-20'), $currency === 'ARS' ? FrozenExchangeRate::SOURCE_PESOS : FrozenExchangeRate::SOURCE_MANUAL);
    }
}
