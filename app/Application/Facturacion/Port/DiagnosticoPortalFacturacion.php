<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ResultadoParametrosPortal;
use App\Application\Facturacion\ResultadoVerificacionPortal;

/**
 * Diagnóstico remoto de la conexión de facturación contra el Portal Vogel.
 *
 * El caso de uso no conoce HTTP: este puerto traduce las respuestas del portal
 * a resultados tipados. El adaptador solo hace consultas GET de lectura:
 * nunca emite, reserva ni guarda un comprobante.
 */
interface DiagnosticoPortalFacturacion
{
    /**
     * Consulta una referencia inexistente en
     * `GET /api/v1/facturacion/por-referencia/{referencia}`: permite saber si
     * la URL responde como Portal Vogel y si acepta la clave de API.
     */
    public function verificarReferencia(int $companyId, string $referencia): ResultadoVerificacionPortal;

    /**
     * Consulta los parámetros de exportación del ambiente configurado
     * (`GET /api/v1/facturacion/exportacion/parametros?environment=...`):
     * empresa/servicio/ambiente habilitados, certificado y CUIT devuelto.
     */
    public function parametrosExportacion(int $companyId): ResultadoParametrosPortal;
}
