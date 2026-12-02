<?php

declare(strict_types=1);

namespace App\Domain\CustomerAccounts;

use DomainException;

/**
 * Deuda comercial prevista de un tramo (#589).
 *
 * Es lo que el cliente va a deber por el tramo según lo cargado en el viaje:
 * cliente, flete de facturación y su moneda, y la cotización estimada. No es
 * deuda exigible ni entra al libro: se muestra aparte del saldo hasta que el
 * tramo se formaliza (memo, factura o cierre interno). Por eso no se le imputan
 * cobros.
 *
 * Los importes viajan en unidades menores enteras (centavos) y la cotización
 * en millonésimas, para que comparar dos versiones del previsto no dependa del
 * error binario de los `float`.
 */
final readonly class LegForecast
{
    private function __construct(
        private int $legId,
        private int $tripId,
        private int $branchId,
        private int $customerId,
        private string $currency,
        private int $amountMinor,
        private ?int $rateMicros,
        private ?int $arsMinor,
    ) {
        if ($legId <= 0 || $tripId <= 0) {
            throw new DomainException('La deuda prevista necesita un tramo.');
        }
        if ($customerId <= 0) {
            throw new DomainException('La deuda prevista necesita un cliente.');
        }
        if ($amountMinor <= 0) {
            throw new DomainException('La deuda prevista debe ser mayor que cero.');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new DomainException('La moneda debe tener tres letras.');
        }
    }

    /**
     * Previsto que corresponde a los datos actuales del tramo. Se llama solo
     * cuando el tramo tiene cliente y flete de facturación (ver
     * `ForecastEligibility`).
     */
    public static function fromLeg(BillableLeg $leg): self
    {
        $customerId = $leg->customerId();
        $amount = $leg->estimatedAmount();
        if ($customerId === null || $amount === null) {
            throw new DomainException('El tramo no tiene cliente o flete de facturación.');
        }

        $currency = strtoupper(trim($leg->estimatedCurrency()));
        $currency = $currency === '' ? Currency::ARS : $currency;
        $amountMinor = Money::toMinor($amount);
        $rate = $leg->estimatedRate();

        if ($currency === Currency::ARS) {
            $rateMicros = 10 ** Money::RATE_SCALE;
            $arsMinor = $amountMinor;
        } elseif ($rate !== null && $rate > 0) {
            $rateMicros = Money::toMinor($rate, Money::RATE_SCALE);
            $arsMinor = Money::multiplyByRate($amountMinor, $rate);
        } else {
            // Sin cotización estimada no se inventa un equivalente en pesos.
            $rateMicros = null;
            $arsMinor = null;
        }

        return new self($leg->legId(), $leg->tripId(), $leg->branchId(), $customerId, $currency, $amountMinor, $rateMicros, $arsMinor);
    }

    /** Reconstruye un previsto guardado. */
    public static function restore(
        int $legId,
        int $tripId,
        int $branchId,
        int $customerId,
        string $currency,
        int $amountMinor,
        ?int $rateMicros,
        ?int $arsMinor,
    ): self {
        return new self($legId, $tripId, $branchId, $customerId, strtoupper($currency), $amountMinor, $rateMicros, $arsMinor);
    }

    /**
     * ¿Las dos versiones prevén la misma deuda? Cliente, moneda, importe y
     * cotización: si todo coincide, guardar otra vez sería un duplicado.
     */
    public function sameTermsAs(self $other): bool
    {
        return $this->legId === $other->legId
            && $this->customerId === $other->customerId
            && $this->currency === $other->currency
            && $this->amountMinor === $other->amountMinor
            && $this->rateMicros === $other->rateMicros;
    }

    /** Un tramo tiene como máximo un previsto vigente. */
    public function activeKey(): string
    {
        return self::keyFor($this->legId);
    }

    public static function keyFor(int $legId): string
    {
        return 'TRAMO:' . $legId;
    }

    public function legId(): int
    {
        return $this->legId;
    }

    public function tripId(): int
    {
        return $this->tripId;
    }

    public function branchId(): int
    {
        return $this->branchId;
    }

    public function customerId(): int
    {
        return $this->customerId;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function amountMinor(): int
    {
        return $this->amountMinor;
    }

    public function rateMicros(): ?int
    {
        return $this->rateMicros;
    }

    /** Equivalente estimado en pesos; `null` si falta la cotización. */
    public function arsMinor(): ?int
    {
        return $this->arsMinor;
    }

    /** @return array<string,mixed> lo que la auditoría guarda de esta versión */
    public function snapshot(): array
    {
        return [
            'tramo_id' => $this->legId,
            'viaje_id' => $this->tripId,
            'cliente_id' => $this->customerId,
            'moneda' => $this->currency,
            'importe_original' => Money::format($this->amountMinor),
            'cotizacion' => $this->rateMicros === null ? null : Money::format($this->rateMicros, Money::RATE_SCALE),
            'importe_ars' => $this->arsMinor === null ? null : Money::format($this->arsMinor),
        ];
    }
}
