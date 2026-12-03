<?php

declare(strict_types=1);

namespace App\Application\Trips;

use DomainException;

/**
 * Lectura de la cotización a ARS de un movimiento del viaje.
 *
 * Normaliza el texto del formulario y lo convierte en un número o en null. La
 * regla de negocio —ARS vale 1, la moneda extranjera usa la cotización de la
 * empresa y la cotización 1 exige confirmación— vive en TripMoneyRules. Este
 * lector solo se ocupa de que el mismo texto produzca el mismo error en la
 * ficha del viaje, el módulo de Combustible y el alta de precios pendientes.
 */
final readonly class TripCostExchangeRate
{
    public static function fromInput(mixed $value): ?float
    {
        $raw = str_replace(',', '.', trim((string) ($value ?? '')));
        if ($raw === '') {
            return null;
        }
        if (! is_numeric($raw) || (float) $raw <= 0) {
            throw new DomainException('La cotización debe ser mayor que cero.');
        }

        return (float) $raw;
    }
}
