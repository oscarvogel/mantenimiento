<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

use DateTimeImmutable;

/**
 * Regla única de atención de lecturas para el dashboard y las notificaciones.
 *
 * Solo se evalúan las dimensiones que el tipo de equipo controla:
 * - 0/0: el equipo no entra al control de lecturas.
 * - solo km: una lectura de horas no cuenta y viceversa.
 * - ambos: se exige la última lectura de cada dimensión; si falta una, el
 *   equipo sigue en atención.
 */
final class ReadingAttentionPolicy
{
    public function evaluate(
        bool $tracksKilometres,
        bool $tracksHours,
        ?DateTimeImmutable $lastKilometres,
        ?DateTimeImmutable $lastHours,
        DateTimeImmutable $today,
        int $staleAfterDays = 7,
    ): ?ReadingAttention {
        if (! $tracksKilometres && ! $tracksHours) {
            return null;
        }

        $staleAfterDays = max(1, $staleAfterDays);
        $today = $today->setTime(0, 0);
        $missing = [];
        $stale = [];
        $staleDates = [];
        $staleDays = 0;

        foreach ([
            ReadingAttention::KM => [$tracksKilometres, $lastKilometres],
            ReadingAttention::HORAS => [$tracksHours, $lastHours],
        ] as $dimension => [$tracked, $last]) {
            if (! $tracked) {
                continue;
            }
            if ($last === null) {
                $missing[] = $dimension;
                continue;
            }

            $lastDate = $last->setTime(0, 0);
            $days = max(0, (int) $today->diff($lastDate)->days);
            if ($days > $staleAfterDays) {
                $stale[] = $dimension;
                $staleDates[$dimension] = $last;
                $staleDays = max($staleDays, $days);
            }
        }

        if ($missing !== []) {
            return new ReadingAttention(
                ReadingAttention::SIN_LECTURA,
                $this->dimension($missing),
                null,
                null,
            );
        }

        if ($stale !== []) {
            $oldest = null;
            $oldestDay = null;
            foreach ($staleDates as $date) {
                $day = $date->setTime(0, 0);
                if ($oldestDay === null || $day < $oldestDay) {
                    $oldest = $date;
                    $oldestDay = $day;
                }
            }

            return new ReadingAttention(
                ReadingAttention::DESACTUALIZADA,
                $this->dimension($stale),
                $oldest,
                $staleDays,
            );
        }

        return null;
    }

    /** @param list<string> $dimensions */
    private function dimension(array $dimensions): string
    {
        if (count($dimensions) > 1) {
            return ReadingAttention::AMBAS;
        }

        return $dimensions[0] ?? ReadingAttention::AMBAS;
    }
}
