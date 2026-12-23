<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\ParametrosExportacion;

/**
 * Puerta hacia los parámetros de exportación del Portal Vogel (países,
 * unidades de medida, incoterms, idiomas y cotización del dólar).
 *
 * El caso de uso no conoce el protocolo HTTP ni la API key de la empresa:
 * el adaptador de infraestructura resuelve la conexión y traduce el
 * contrato, y los errores de configuración o disponibilidad se expresan con
 * las mismas excepciones que el resto de Facturación.
 */
interface ExportacionParametrosReader
{
    /**
     * @throws ArcaConfigurationException cuando la conexión falta o el portal la rechaza
     * @throws ArcaUnavailableException cuando el portal no responde o devuelve datos ilegibles
     */
    public function parameters(int $companyId): ParametrosExportacion;
}
