<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Decimal;
use DomainException;

/**
 * Normaliza lo que el operador escribe en un campo decimal de Facturación.
 *
 * La pantalla usa `parseScaled` y acepta coma decimal, punto decimal y miles
 * con separador (por ejemplo `250,00`, `250.00` o `1.234,56`). El dominio
 * sigue trabajando solo con strings canónicos con punto (`250.0000`): la
 * traducción del input de pantalla ocurre acá, en la capa de aplicación, y no
 * contamina `Decimal`/`Cantidad`/`PrecioUnitario`.
 */
final class NormalizadorDecimal
{
    public static function normalizar(string $valor, int $escala, string $campo): string
    {
        $raw = preg_replace('/\s+/u', '', trim($valor)) ?? '';
        if ($raw === '') {
            throw new DomainException('El valor de ' . $campo . ' es obligatorio.');
        }

        if (str_contains($raw, ',') && str_contains($raw, '.')) {
            if (strrpos($raw, ',') > strrpos($raw, '.')) {
                $raw = str_replace('.', '', $raw);
                $raw = str_replace(',', '.', $raw);
            } else {
                $raw = str_replace(',', '', $raw);
            }
        } else {
            $raw = str_replace(',', '.', $raw);
        }

        $patron = $escala === 0
            ? '/^\d+$/'
            : '/^\d+(?:\.\d{1,' . $escala . '})?$/';
        if (preg_match($patron, $raw) !== 1) {
            throw new DomainException(
                'El valor de ' . $campo . ' debe ser un decimal no negativo con hasta ' . $escala . ' decimales.'
            );
        }

        return Decimal::format(Decimal::parse($raw, $escala, $campo), $escala);
    }
}
