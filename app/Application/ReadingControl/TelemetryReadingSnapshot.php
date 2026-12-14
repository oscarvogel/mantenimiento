<?php

declare(strict_types=1);

namespace App\Application\ReadingControl;

use DateTimeImmutable;

/**
 * Última instantánea de telemetría útil para un equipo.
 *
 * Es una proyección de solo lectura: no es una entidad ni una lectura
 * aceptada. La telemetría solo se convierte en lectura cuando un operador la
 * acepta explícitamente desde el Control de lecturas.
 */
final readonly class TelemetryReadingSnapshot
{
    public function __construct(
        public int $equipmentId,
        public int $integrationId,
        public ?int $kilometers,
        public ?DateTimeImmutable $observedAt,
        public ?string $provider,
        public ?string $externalUnitId,
        public bool $absent,
    ) {
    }
}
