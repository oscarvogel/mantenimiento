<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\EmisorFiscalStore;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\CatalogoFiscal;

/**
 * Prepara la pantalla «Configuración de facturación».
 *
 * Exige `facturacion.configurar` y resuelve la empresa siempre desde el actor.
 * La conexión viaja enmascarada: la clave nunca llega a la respuesta.
 */
final class GetConfiguracionFacturacion
{
    public function __construct(
        private readonly FacturacionConnectionSettings $conexiones,
        private readonly EmisorFiscalStore $emisores,
        private readonly ComprobanteReadModel $readModel,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor): array
    {
        $companyId = FacturacionAccess::configure($actor);

        $conexion = $this->conexiones->vista($companyId);
        $emisor = $this->emisores->find($companyId);

        return [
            'conexion' => $conexion?->toArray(),
            'emisor' => $emisor === null ? null : [
                'cuit' => $emisor->cuit,
                'razon_social' => $emisor->razonSocial,
                'nombre_fantasia' => $emisor->nombreFantasia,
                'domicilio' => $emisor->domicilio,
                'localidad' => $emisor->localidad,
                'provincia' => $emisor->provincia,
                'codigo_postal' => $emisor->codigoPostal,
                'condicion_iva_id' => $emisor->condicionIvaId,
                'ingresos_brutos' => $emisor->ingresosBrutos,
                'inicio_actividades' => $emisor->inicioActividades,
            ],
            'alicuotas' => $this->readModel->alicuotas($companyId),
            'ambientes' => FacturacionConnection::AMBIENTES,
            'condicionesIva' => CatalogoFiscal::CONDICIONES_IVA,
            'tiposDocumento' => CatalogoFiscal::TIPOS_DOCUMENTO,
        ];
    }
}
