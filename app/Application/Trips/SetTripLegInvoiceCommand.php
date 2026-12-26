<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Domain\Trips\TripLegAmount;
use DomainException;

/** Carga o cambio del flete de facturación de un tramo. */
final readonly class SetTripLegInvoiceCommand
{
    public function __construct(
        public int $tripId,
        public int $legId,
        public TripLegAmount $invoice,
        public string $reason = '',
    ) {
    }

    /** @param array<string,mixed> $input */
    public static function fromInput(array $input): self
    {
        $tripId = filter_var($input['viaje_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $legId = filter_var($input['leg_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($tripId === false || $legId === false) {
            throw new DomainException('El tramo solicitado no es válido.');
        }

        $amount = self::number($input['flete_facturacion'] ?? null);
        if ($amount === null) {
            throw new DomainException('Ingresá el flete de facturación del tramo.');
        }
        if ($amount < 0) {
            throw new DomainException('El flete de facturación no puede ser negativo.');
        }

        $currency = strtoupper(self::text($input['moneda'] ?? null));
        $currency = $currency === '' ? 'ARS' : $currency;
        $rate = 1.0;
        if ($currency !== 'ARS') {
            $rate = self::number($input['cotizacion'] ?? null);
            if ($rate === null) {
                throw new DomainException('Ingresá la cotización a ARS para el flete de facturación en ' . $currency . '.');
            }
            if ($rate <= 0) {
                throw new DomainException('La cotización del flete debe ser mayor que cero.');
            }
        }

        return new self(
            (int) $tripId,
            (int) $legId,
            new TripLegAmount($amount, $currency, $rate),
            self::text($input['motivo_correccion'] ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function number(mixed $value): ?float
    {
        $raw = str_replace(',', '.', self::text($value));
        if ($raw === '') {
            return null;
        }
        if (! is_numeric($raw) || ! is_finite((float) $raw)) {
            throw new DomainException('Ingresá un número válido para el flete de facturación y su cotización.');
        }

        return (float) $raw;
    }
}
