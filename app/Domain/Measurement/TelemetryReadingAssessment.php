<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

/**
 * Resultado puro de evaluar si una instantánea de telemetría puede aceptarse
 * como lectura manual del equipo.
 *
 * No todas las situaciones se resuelven igual: una telemetría sin datos no es
 * lo mismo que una telemetría menor al odómetro vigente o que un salto
 * imposible. El operador necesita un motivo concreto para decidir.
 */
final readonly class TelemetryReadingAssessment
{
    public const ACCEPTABLE = 'ACEPTABLE';
    public const NO_TELEMETRY = 'SIN_TELEMETRIA';
    public const ABSENT = 'TELEMETRIA_AUSENTE';
    public const UNCHANGED = 'SIN_CAMBIOS';
    public const LOWER = 'TELEMETRIA_MENOR';
    public const IMPLAUSIBLE = 'SALTO_IMPLAUSIBLE';
    public const STALE = 'TELEMETRIA_ANTERIOR';

    public function __construct(
        public string $status,
        public ?string $message = null,
    ) {
    }

    public function canAccept(): bool
    {
        return $this->status === self::ACCEPTABLE;
    }
}
