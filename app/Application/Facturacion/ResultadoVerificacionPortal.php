<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Resultado de comprobar la conexión con una referencia inexistente del
 * Portal Vogel. Traduce el contrato HTTP a un estado de aplicación.
 */
final readonly class ResultadoVerificacionPortal
{
    /** 404 con detail.status = no_recibida: es el Portal y acepta la clave. */
    public const CLAVE_VALIDA = 'clave_valida';

    /** 401 con detalle del Portal: es el Portal pero rechaza la clave. */
    public const CLAVE_RECHAZADA = 'clave_rechazada';

    /** Respuesta sin el formato esperado (por ejemplo 200 con HTML o un 404 de proxy). */
    public const URL_INVALIDA = 'url_invalida';

    /** Sin respuesta o tiempo agotado. */
    public const SIN_RESPUESTA = 'sin_respuesta';

    /** 5xx: el Portal respondió con un error. */
    public const ERROR_PORTAL = 'error_portal';

    public function __construct(
        public string $estado,
        public string $detalle = '',
    ) {
    }
}
