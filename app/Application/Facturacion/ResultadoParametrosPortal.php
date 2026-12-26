<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

/**
 * Resultado de consultar los parámetros de exportación del Portal Vogel.
 *
 * El detalle es siempre texto saneado por el adaptador (nunca incluye la
 * clave de API) y el CUIT devuelto es el que informa el Portal para el
 * certificado emisor, si lo trae.
 */
final readonly class ResultadoParametrosPortal
{
    /** 200 con el cuerpo esperado. */
    public const OK = 'ok';

    /** 400 «Produccion ARCA no esta habilitada» o 403 de entidad/servicio/ambiente/perfil. */
    public const EMPRESA_NO_HABILITADA = 'empresa_no_habilitada';

    /** 400 «No existe certificado fiscal activo…». */
    public const SIN_CERTIFICADO = 'sin_certificado';

    /** 403 «…tipo de comprobante solicitado»: la clave no permite exportación. */
    public const EXPORTACION_NO_PERMITIDA = 'exportacion_no_permitida';

    /** 422 o 503: el certificado está cargado pero ARCA no respondió o no está autorizado. */
    public const CERTIFICADO_INCIERTO = 'certificado_incierto';

    /** 400 o 403 con un mensaje no reconocido. */
    public const RECHAZO_DESCONOCIDO = 'rechazo_desconocido';

    /** Sin respuesta o tiempo agotado. */
    public const SIN_RESPUESTA = 'sin_respuesta';

    /** 5xx del Portal. */
    public const ERROR_PORTAL = 'error_portal';

    /** Respuesta sin el formato esperado (HTML, 200 ilegible u otro estado). */
    public const URL_INVALIDA = 'url_invalida';

    public function __construct(
        public string $estado,
        public string $detalle = '',
        public ?string $cuitDevuelto = null,
    ) {
    }
}
