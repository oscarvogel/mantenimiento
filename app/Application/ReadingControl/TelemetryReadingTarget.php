<?php

declare(strict_types=1);

namespace App\Application\ReadingControl;

use DateTimeImmutable;

/**
 * Datos mínimos de un equipo para evaluar y aceptar su telemetría.
 */
final readonly class TelemetryReadingTarget
{
    public function __construct(
        public int $equipmentId,
        public int $branchId,
        public string $equipmentCode,
        public ?int $currentKm,
        public ?DateTimeImmutable $lastReadingAt,
        public ?TelemetryReadingSnapshot $snapshot,
    ) {
    }
}
