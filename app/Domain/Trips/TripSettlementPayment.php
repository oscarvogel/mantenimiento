<?php

declare(strict_types=1);

namespace App\Domain\Trips;

use DateTimeImmutable;
use DomainException;

/**
 * Pago de la liquidación del chofer por un viaje.
 *
 * El total arreglado con el chofer es:
 *
 *   comisión + otros haberes + gastos que adelantó
 *   − anticipos de sueldo − saldo de caja del viaje
 *
 * Ojo con la caja: es el saldo pendiente de rendir (caja inicial + anticipos
 * de viaje − gastos pagados con caja − devoluciones), no la caja inicial
 * bruta. Si se restara la caja bruta y además los anticipos se descontaría dos
 * veces el mismo dinero.
 *
 * El total se calcula acá, no se acepta como dato suelto: así el comprobante
 * siempre reconcilia con su desglose.
 */
final readonly class TripSettlementPayment
{
    public function __construct(
        private int $employeeId,
        private DateTimeImmutable $paidAt,
        private float $commission,
        private float $otherEarnings,
        private float $driverExpenses,
        private float $advances,
        private float $cash,
        private ?int $paymentMethodId = null,
        private ?string $receipt = null,
        private ?string $notes = null,
    ) {
        if ($employeeId <= 0) {
            throw new DomainException('El chofer de la liquidación no es válido.');
        }
        if ($commission < 0 || $otherEarnings < 0 || $driverExpenses < 0) {
            throw new DomainException('Los conceptos a favor del chofer no pueden ser negativos.');
        }
        if ($advances < 0) {
            throw new DomainException('Los anticipos de sueldo no pueden ser negativos.');
        }
        if ($paymentMethodId !== null && $paymentMethodId <= 0) {
            throw new DomainException('El medio de pago de la liquidación no es válido.');
        }
    }

    public function employeeId(): int
    {
        return $this->employeeId;
    }

    public function paidAt(): DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function commission(): float
    {
        return round($this->commission, 2);
    }

    public function otherEarnings(): float
    {
        return round($this->otherEarnings, 2);
    }

    public function driverExpenses(): float
    {
        return round($this->driverExpenses, 2);
    }

    public function advances(): float
    {
        return round($this->advances, 2);
    }

    public function cash(): float
    {
        return round($this->cash, 2);
    }

    public function paymentMethodId(): ?int
    {
        return $this->paymentMethodId;
    }

    public function receipt(): ?string
    {
        $receipt = trim((string) $this->receipt);

        return $receipt === '' ? null : $receipt;
    }

    public function notes(): ?string
    {
        $notes = trim((string) $this->notes);

        return $notes === '' ? null : $notes;
    }

    /** Total arreglado con el chofer. Puede ser negativo si debe rendir. */
    public function total(): float
    {
        return round(
            $this->commission()
            + $this->otherEarnings()
            + $this->driverExpenses()
            - $this->advances()
            - $this->cash(),
            2,
        );
    }
}
