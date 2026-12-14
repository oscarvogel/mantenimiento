<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

use App\Domain\Assets\SaltoKilometrico;
use DateTimeImmutable;

/**
 * Regla única para decidir si el kilometraje de una instantánea de telemetría
 * se puede aceptar manualmente como lectura del equipo.
 *
 * La telemetría es una propuesta, no una lectura aceptada: nunca se aplica
 * sola. Esta política solo habilita la revisión y bloquea los casos en los que
 * aceptarla contaminaría el odómetro o retrocedería el historial.
 */
final class TelemetryReadingPolicy
{
    public function evaluate(
        ?int $currentKm,
        ?DateTimeImmutable $lastReadingAt,
        ?int $telemetryKm,
        ?DateTimeImmutable $observedAt,
        bool $absent = false,
    ): TelemetryReadingAssessment {
        if ($telemetryKm === null) {
            return new TelemetryReadingAssessment(
                TelemetryReadingAssessment::NO_TELEMETRY,
                'No hay kilometraje de telemetría disponible para este equipo.',
            );
        }

        if ($absent) {
            return new TelemetryReadingAssessment(
                TelemetryReadingAssessment::ABSENT,
                'La última lectura de telemetría figura como ausente; no se puede aceptar sin una observación vigente.',
            );
        }

        if ($observedAt === null) {
            return new TelemetryReadingAssessment(
                TelemetryReadingAssessment::STALE,
                'La telemetría no informa fecha de observación.',
            );
        }

        if ($currentKm !== null) {
            if ($telemetryKm < $currentKm) {
                return new TelemetryReadingAssessment(
                    TelemetryReadingAssessment::LOWER,
                    'La telemetría marca menos kilómetros que la última lectura. Revisá o corregí la lectura antes de aceptar.',
                );
            }

            if ($telemetryKm === $currentKm) {
                return new TelemetryReadingAssessment(
                    TelemetryReadingAssessment::UNCHANGED,
                    'La telemetría coincide con la última lectura; no hay un kilometraje nuevo para aceptar.',
                );
            }
        }

        if ($lastReadingAt !== null && $observedAt <= $lastReadingAt) {
            return new TelemetryReadingAssessment(
                TelemetryReadingAssessment::STALE,
                'La telemetría es anterior o igual a la última lectura registrada.',
            );
        }

        if ($currentKm !== null && (new SaltoKilometrico($currentKm, $telemetryKm))->esImplausible()) {
            return new TelemetryReadingAssessment(
                TelemetryReadingAssessment::IMPLAUSIBLE,
                'La telemetría tiene un salto de kilometraje imposible. No se puede aceptar sin revisar el odómetro.',
            );
        }

        return new TelemetryReadingAssessment(TelemetryReadingAssessment::ACCEPTABLE);
    }
}
