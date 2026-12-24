<?php

declare(strict_types=1);

namespace App\Domain\Trips;

use DateTimeImmutable;

/**
 * Datos comerciales de un tramo tal como quedaron guardados, para compararlos
 * con una edición propuesta sin depender de cómo estén escritos.
 *
 * El flete y la base de liquidación, los kilómetros, las toneladas, las notas
 * y el código no forman parte del dato comercial: se pueden seguir editando
 * aunque el tramo ya esté facturado.
 */
final readonly class TripLegCommercialData
{
    public function __construct(
        public ?int $customerId,
        public string $origin,
        public string $destination,
        public ?int $originLocalityId,
        public ?int $destinationLocalityId,
        public ?DateTimeImmutable $startDate,
        public ?DateTimeImmutable $endDate,
        public string $currency,
        public float $exchangeRate,
        public ?float $invoiceAmount,
    ) {
    }

    public static function fromLeg(TripLeg $leg): self
    {
        $invoice = $leg->invoice();

        return new self(
            $leg->customerId(),
            $leg->origin(),
            $leg->destination(),
            $leg->originLocalityId(),
            $leg->destinationLocalityId(),
            $leg->startDate(),
            $leg->endDate(),
            $invoice->currency(),
            $invoice->exchangeRate(),
            $invoice->amount(),
        );
    }

    /**
     * Campos comerciales que cambian respecto de la versión propuesta.
     *
     * @return list<string> nombres legibles de los campos modificados
     */
    public function changedFields(TripLeg $leg): array
    {
        $candidate = self::fromLeg($leg);
        $changed = [];

        if ($this->customerId !== $candidate->customerId) {
            $changed[] = 'cliente';
        }
        if ($this->placeChanged($this->originLocalityId, $this->origin, $candidate->originLocalityId, $candidate->origin)) {
            $changed[] = 'origen';
        }
        if ($this->placeChanged($this->destinationLocalityId, $this->destination, $candidate->destinationLocalityId, $candidate->destination)) {
            $changed[] = 'destino';
        }
        if (! $this->sameDay($this->startDate, $candidate->startDate)) {
            $changed[] = 'fecha de inicio';
        }
        if (! $this->sameDay($this->endDate, $candidate->endDate)) {
            $changed[] = 'fecha de fin';
        }
        if ($this->normalizedCurrency() !== $candidate->normalizedCurrency()) {
            $changed[] = 'moneda';
        }
        if (! $this->sameDecimal($this->exchangeRate, $candidate->exchangeRate, 6)) {
            $changed[] = 'cotización';
        }
        if (! $this->sameNullableDecimal($this->invoiceAmount, $candidate->invoiceAmount, 4)) {
            $changed[] = 'flete de facturación';
        }

        return $changed;
    }

    /**
     * Si ambos lados tienen localidad, manda el id; si falta en alguno, se
     * comparan los nombres normalizados.
     */
    private function placeChanged(?int $storedLocalityId, string $storedName, ?int $candidateLocalityId, string $candidateName): bool
    {
        if ($storedLocalityId !== null && $candidateLocalityId !== null) {
            return $storedLocalityId !== $candidateLocalityId;
        }

        return $this->normalizeText($storedName) !== $this->normalizeText($candidateName);
    }

    private function sameDay(?DateTimeImmutable $left, ?DateTimeImmutable $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $left->format('Y-m-d') === $right->format('Y-m-d');
    }

    private function normalizedCurrency(): string
    {
        return strtoupper(trim($this->currency));
    }

    private function sameNullableDecimal(?float $left, ?float $right, int $scale): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $this->sameDecimal($left, $right, $scale);
    }

    private function sameDecimal(float $left, float $right, int $scale): bool
    {
        return number_format(round($left, $scale), $scale, '.', '')
            === number_format(round($right, $scale), $scale, '.', '');
    }

    private function normalizeText(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return $collapsed ?? trim($value);
    }
}
