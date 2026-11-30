<?php

declare(strict_types=1);

namespace App\Domain\Trips;

use DomainException;

/**
 * Destino de una carga de combustible del viaje.
 *
 * El tractor es el que se mide en L/100 km. La cámara fría (equipo de frío del
 * acoplado) se carga en el mismo viaje y suma como costo, pero no como consumo
 * del camión: sumarla inflaba el rendimiento y el promedio de la flota.
 */
enum TripFuelDestination: string
{
    case Tractor = 'TRACTOR';
    case CamaraFria = 'CAMARA_FRIA';

    /**
     * Interpreta el valor del formulario. Vacío significa tractor: es el
     * destino de una carga normal y el valor de las cargas históricas.
     */
    public static function fromInput(?string $value): self
    {
        $raw = strtoupper(trim((string) $value));
        if ($raw === '') {
            return self::Tractor;
        }

        return self::tryFrom($raw)
            ?? throw new DomainException('El destino del combustible debe ser «Camión» o «Cámara fría».');
    }

    public function countsForTruckConsumption(): bool
    {
        return $this === self::Tractor;
    }

    public function label(): string
    {
        return match ($this) {
            self::Tractor => 'Camión',
            self::CamaraFria => 'Cámara fría',
        };
    }
}
