<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

use DateTimeImmutable;

/**
 * Resultado de evaluar si un equipo necesita atención por sus lecturas.
 *
 * La dimensión (`KM`, `HORAS` o `AMBAS`) indica qué lectura controla el tipo
 * de equipo y dispara la observación. Un tipo que no controla ninguna no debe
 * generar este resultado: el equipo queda fuera del control de lecturas.
 */
final readonly class ReadingAttention
{
    public const SIN_LECTURA = 'SIN_LECTURA';
    public const DESACTUALIZADA = 'DESACTUALIZADA';

    public const KM = 'KM';
    public const HORAS = 'HORAS';
    public const AMBAS = 'AMBAS';

    public function __construct(
        public string $status,
        public string $dimension,
        public ?DateTimeImmutable $lastReadingDate,
        public ?int $daysSinceReading,
    ) {
    }

    public function statusLabel(): string
    {
        return $this->status === self::SIN_LECTURA ? 'Sin lectura' : 'Lectura antigua';
    }

    public function detail(): string
    {
        $dimension = match ($this->dimension) {
            self::KM => 'km',
            self::HORAS => 'horas',
            default => 'km ni horas',
        };

        if ($this->status === self::SIN_LECTURA) {
            return 'Nunca registró ' . $dimension;
        }

        return 'Hace ' . (int) $this->daysSinceReading . ' días que no registra ' . $dimension;
    }

    public function lastReadingDateString(): ?string
    {
        return $this->lastReadingDate?->format('Y-m-d');
    }
}
