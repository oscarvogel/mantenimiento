<?php

declare(strict_types=1);

namespace App\Domain\Trips;

/**
 * Resultado del cálculo de la liquidación del chofer.
 *
 * Además del {@see TripSettlement} conserva el porcentaje efectivo y su origen,
 * el chofer responsable y el motivo cuando todavía no se puede liquidar. El
 * desglose de caja (anticipos de sueldo RETIRO y saldo del viaje) queda
 * expuesto para que la cuenta corriente del chofer arme sus renglones con el
 * mismo cálculo, sin repetir fórmulas.
 */
final readonly class TripSettlementCalculation
{
    /** @param array<int,?float> $legCommissions Comisión por tramo, indexada por id de tramo. */
    public function __construct(
        private ?TripSettlement $settlement,
        private ?float $percentage,
        private ?string $percentageSource,
        private ?int $driverId,
        private ?string $driverLabel,
        private ?string $unavailableReason,
        private float $otherEarningsAmount,
        private array $legCommissions,
        private ?float $totalCommission,
        private float $driverExpenses,
        private float $advances,
        private float $cash,
    ) {
    }

    public function settlement(): ?TripSettlement
    {
        return $this->settlement;
    }

    public function isCalculable(): bool
    {
        return $this->settlement !== null;
    }

    public function percentage(): ?float
    {
        return $this->percentage;
    }

    public function percentageSource(): ?string
    {
        return $this->percentageSource;
    }

    public function driverId(): ?int
    {
        return $this->driverId;
    }

    public function driverLabel(): ?string
    {
        return $this->driverLabel;
    }

    public function unavailableReason(): ?string
    {
        return $this->unavailableReason;
    }

    /** Otros haberes ya filtrados por el chofer responsable cuando hay uno solo. */
    public function otherEarningsAmount(): float
    {
        return $this->otherEarningsAmount;
    }

    /** Comisión total del viaje; null si falta porcentaje o base de algún tramo. */
    public function totalCommission(): ?float
    {
        return $this->totalCommission;
    }

    public function legCommission(int $legId): ?float
    {
        return $this->legCommissions[$legId] ?? null;
    }

    /** @return array<int,?float> */
    public function legCommissions(): array
    {
        return $this->legCommissions;
    }

    public function driverExpenses(): float
    {
        return $this->driverExpenses;
    }

    /** Adelantos de sueldo: movimientos de caja de tipo RETIRO. */
    public function advances(): float
    {
        return $this->advances;
    }

    /**
     * Caja del viaje: entregado sin RETIRO − devuelto − gastos pagados de caja.
     * Positivo = el chofer debe rendir; negativo = la empresa le debe.
     */
    public function cash(): float
    {
        return $this->cash;
    }
}
