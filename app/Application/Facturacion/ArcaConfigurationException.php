<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use RuntimeException;

/**
 * La conexion de facturacion de la empresa esta mal configurada o el portal
 * la rechaza: sin conexion activa, HTTP 401, 403 o 400.
 *
 * No es un problema de ARCA ni del comprobante: es un problema de configuracion
 * que se resuelve corrigiendo la conexion de la empresa, no reintentando.
 */
final class ArcaConfigurationException extends RuntimeException
{
}
