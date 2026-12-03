<?php

declare(strict_types=1);

namespace App\Domain\Trips;

/**
 * Resultado de la empresa para un viaje: facturación, costo operativo y margen.
 *
 * Es la misma regla que muestra la ficha del viaje y el resumen PDF. La
 * comisión del chofer se calcula sobre el flete de liquidación, no sobre el
 * flete facturado al cliente. La caja del chofer no es costo del viaje.
 *
 * Cuando falta un dato mínimo (facturación incompleta o comisión no resuelta)
 * el costo o el margen quedan en null: nunca se completa con cero.
 */
final readonly class TripCompanyResult
{
    private function __construct(
        private ?float $revenue,
        private ?float $cost,
        private ?float $margin,
        private ?float $marginPct,
        private float $fuel,
        private float $expenses,
        private ?float $commission,
        private float $otherEarnings,
        private ?int $km,
        private float $liters,
    ) {
    }

    public static function fromTotals(
        ?float $revenue,
        float $fuel,
        float $expenses,
        ?float $commission,
        float $otherEarnings,
        bool $hasLegs,
        ?int $km,
        float $liters,
    ): self {
        $cost = $commission === null
            ? null
            : round($fuel + $expenses + $commission + $otherEarnings, 2);
        $margin = $revenue === null || $cost === null || ! $hasLegs
            ? null
            : round($revenue - $cost, 2);
        $marginPct = $margin === null || $revenue === null || $revenue <= 0.0
            ? null
            : round($margin / $revenue * 100, 1);

        return new self(
            $revenue === null ? null : round($revenue, 2),
            $cost,
            $margin,
            $marginPct,
            round($fuel, 2),
            round($expenses, 2),
            $commission === null ? null : round($commission, 2),
            round($otherEarnings, 2),
            $km === null || $km <= 0 ? null : $km,
            round($liters, 2),
        );
    }

    public function revenue(): ?float
    {
        return $this->revenue;
    }

    public function cost(): ?float
    {
        return $this->cost;
    }

    public function margin(): ?float
    {
        return $this->margin;
    }

    public function marginPct(): ?float
    {
        return $this->marginPct;
    }

    public function fuel(): float
    {
        return $this->fuel;
    }

    public function expenses(): float
    {
        return $this->expenses;
    }

    public function commission(): ?float
    {
        return $this->commission;
    }

    public function otherEarnings(): float
    {
        return $this->otherEarnings;
    }

    public function km(): ?int
    {
        return $this->km;
    }

    public function liters(): float
    {
        return $this->liters;
    }

    public function hasResult(): bool
    {
        return $this->margin !== null;
    }
}
