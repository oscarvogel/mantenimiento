<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;

/**
 * Regla única de espera mínima desde la creación de un comprobante pendiente.
 *
 * La usan el reintento (para reenviar un pendiente sin código de riesgo solo
 * después de la espera) y el descarte (que no se permite antes). La creación
 * se toma del primer estado del historial, que es cuando el comprobante quedó
 * pendiente ante el portal.
 */
final class ReglaDeEsperaComprobante
{
    public const MINUTOS = 10;
    public const SEGUNDOS = self::MINUTOS * 60;

    public function transcurrida(Comprobante $comprobante, DateTimeImmutable $ahora): bool
    {
        $historial = $comprobante->historial();
        $creado = $historial === [] ? null : $historial[0]->fecha();

        if ($creado === null) {
            return false;
        }

        return ($ahora->getTimestamp() - $creado->getTimestamp()) > self::SEGUNDOS;
    }
}
