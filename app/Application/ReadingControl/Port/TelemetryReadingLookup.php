<?php

declare(strict_types=1);

namespace App\Application\ReadingControl\Port;

use App\Application\ReadingControl\TelemetryReadingSnapshot;
use App\Application\ReadingControl\TelemetryReadingTarget;

/**
 * Lectura de la última instantánea de telemetría desde la proyección de
 * estado actual. El adaptador recorta siempre por empresa y prefiere el
 * vínculo principal activo.
 */
interface TelemetryReadingLookup
{
    /**
     * @param list<int> $equipmentIds
     *
     * @return array<int, TelemetryReadingSnapshot> indexado por equipo
     */
    public function snapshotsFor(int $companyId, array $equipmentIds): array;

    public function target(int $companyId, int $equipmentId): ?TelemetryReadingTarget;
}
