<?php

declare(strict_types=1);

namespace App\Application\Trips;

use DomainException;

/**
 * Cotización a ARS de un movimiento de costo del viaje.
 *
 * Un movimiento en pesos no necesita cotización: vale 1. Uno en moneda
 * extranjera sí, y tiene que ser real: guardar un anticipo de BRL 300 como
 * ARS 300 deja la liquidación del chofer con un importe que no existe. Por eso
 * la cotización vacía se rechaza y la cotización 1 también: en este sistema la
 * moneda base es el peso y ninguna moneda extranjera vale un peso.
 *
 * Lo usan la ficha del viaje, el módulo de Combustible y el alta de haberes
 * para que el mismo dato no se interprete distinto en cada pantalla.
 */
final readonly class TripCostExchangeRate
{
    public static function fromInput(mixed $value, string $currency): float
    {
        $currency = strtoupper(trim($currency));
        $raw = str_replace(',', '.', trim((string) ($value ?? '')));

        if ($raw === '') {
            if ($currency === 'ARS') {
                return 1.0;
            }

            throw new DomainException('Indicá la cotización a ARS del movimiento en ' . $currency . '.');
        }
        if (! is_numeric($raw) || (float) $raw <= 0) {
            throw new DomainException('La cotización del movimiento debe ser mayor que cero.');
        }

        $rate = (float) $raw;
        if ($currency !== 'ARS' && $rate === 1.0) {
            throw new DomainException('La cotización de ' . $currency . ' no puede ser 1,00: ingresá cuántos pesos vale 1 ' . $currency . '.');
        }

        return $rate;
    }
}
