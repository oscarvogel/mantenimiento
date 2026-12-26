<?php

declare(strict_types=1);

namespace App\Presentation;

/**
 * Regreso al listado de viajes operativos con el panel de cierre abierto.
 *
 * Solo se acepta la ruta interna del listado (con sus filtros en la query):
 * nunca un destino externo ni el detalle de un viaje. La usan los controladores
 * que reciben `volver` desde el panel de cierre.
 */
final class TripClosingReturn
{
    private const PATTERN = '#^/viajes/operativos(/[1-9][0-9]*/resultado-empresa|\?[A-Za-z0-9_=&%+.\-~]*)?$#D';

    public static function sanitize(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));

        return $raw !== '' && preg_match(self::PATTERN, $raw) === 1 ? $raw : null;
    }
}
