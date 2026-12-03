<?php

declare(strict_types=1);

namespace App\Domain\Trips;

use DomainException;

/**
 * Destino de una carga de combustible del viaje.
 *
 * El tractor es el que se mide en L/100 km. La cámara fría (equipo de frío del
 * acoplado) y la urea (AdBlue) se cargan en el mismo viaje y suman como costo,
 * pero no como consumo del camión: sumarlas inflaba el rendimiento y el
 * promedio de la flota.
 */
enum TripFuelDestination: string
{
    case Tractor = 'TRACTOR';
    case CamaraFria = 'CAMARA_FRIA';
    case Urea = 'UREA';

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
            ?? throw new DomainException('El destino del combustible debe ser «Camión», «Cámara fría» o «Urea».');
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
            self::Urea => 'Urea',
        };
    }

    /** Etiqueta tolerante para valores viejos o desconocidos. */
    public static function labelFor(?string $value): string
    {
        $raw = strtoupper(trim((string) $value));

        return self::tryFrom($raw)?->label() ?? 'Camión';
    }
}
