<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use RuntimeException;

/**
 * ARCA (a traves del portal) no responde o responde algo ilegible: falla de
 * transporte, timeout, HTTP 503 o JSON invalido.
 *
 * Ante esta excepcion el estado del comprobante es incierto: el caller debe
 * consultar por la referencia externa (`statusByReference`) antes de
 * reintentar, nunca reintentar `authorize()` con otra referencia.
 */
final class ArcaUnavailableException extends RuntimeException
{
}
