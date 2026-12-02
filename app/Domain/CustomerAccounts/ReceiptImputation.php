<?php

declare(strict_types=1);

namespace App\Domain\CustomerAccounts;

use DomainException;

/**
 * Imputación pedida por un recibo a un documento concreto (#536), en la moneda
 * del documento.
 *
 * Es la intención del recibo. La imputación económica —el reparto del valor
 * histórico y la diferencia de cambio— la hace el libro de cobranzas (#588)
 * contra un medio del recibo de la misma moneda: no se compensan monedas
 * distintas.
 */
final readonly class ReceiptImputation
{
    private string $currency;

    public function __construct(
        private int $chargeId,
        string $currency,
        private int $amountMinor,
    ) {
        if ($chargeId <= 0) {
            throw new DomainException('Elegí el documento al que se imputa el pago.');
        }
        if ($amountMinor <= 0) {
            throw new DomainException('El importe imputado debe ser mayor que cero.');
        }
        $this->currency = Currency::fromCode($currency)->code();
    }

    public static function fromDecimal(int $chargeId, string $currency, string|int|float $amount, int $scale = Money::SCALE): self
    {
        return new self($chargeId, $currency, Money::toMinor($amount, $scale));
    }

    public function chargeId(): int
    {
        return $this->chargeId;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    /** Importe en la moneda del documento, en unidades menores. */
    public function amountMinor(): int
    {
        return $this->amountMinor;
    }

    public function amount(): float
    {
        return Money::toDecimal($this->amountMinor);
    }

    /** @return array{cargo_id:int,moneda:string,importe_original:string} */
    public function snapshot(): array
    {
        return ['cargo_id' => $this->chargeId, 'moneda' => $this->currency, 'importe_original' => Money::format($this->amountMinor)];
    }
}
