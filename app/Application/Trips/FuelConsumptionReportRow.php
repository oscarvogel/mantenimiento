<?php

declare(strict_types=1);

namespace App\Application\Trips;

use DateTimeImmutable;

/**
 * Fila normalizada de un reporte de consumos de tarjeta.
 *
 * No es una entidad de dominio: es el DTO de entrada del importador. Los
 * errores de formato de la fila no cortan la lectura; se muestran en la
 * vista previa para que el operador sepa qué corregir.
 */
final readonly class FuelConsumptionReportRow
{
    /** @param list<string> $errors */
    public function __construct(
        public int $line,
        public ?DateTimeImmutable $date,
        public float $liters,
        public float $amount,
        public string $plate,
        public string $station,
        public string $receipt,
        public string $product,
        public string $driver,
        public string $currency,
        public ?int $odometer,
        public array $errors = [],
        public bool $receiptIsUnique = false,
        public string $reference = '',
    ) {
    }
}
