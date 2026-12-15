<?php

declare(strict_types=1);

namespace App\Domain\Trips;

use DomainException;

/**
 * Motivo de una corrección de tramo de un viaje finalizado.
 *
 * La corrección es una operación explícita y auditada: sin un motivo humano
 * de entre 5 y 255 caracteres no se puede distinguir de una edición común.
 */
final readonly class TripLegCorrectionReason
{
    public const MIN_LENGTH = 5;
    public const MAX_LENGTH = 255;

    private function __construct(private string $value)
    {
    }

    public static function desdeString(string $value): self
    {
        $value = trim($value);
        if ($value === '') {
            throw new DomainException('Indicá el motivo de la corrección del tramo.');
        }
        if (mb_strlen($value) < self::MIN_LENGTH) {
            throw new DomainException('El motivo de la corrección debe tener al menos ' . self::MIN_LENGTH . ' caracteres.');
        }
        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new DomainException('El motivo de la corrección no puede superar los ' . self::MAX_LENGTH . ' caracteres.');
        }

        return new self($value);
    }

    public function valor(): string
    {
        return $this->value;
    }
}
