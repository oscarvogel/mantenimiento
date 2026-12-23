<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use App\Application\Facturacion\Port\ExportacionParametrosReader;
use App\Application\Identity\ActorContext;

/**
 * Devuelve los parámetros de exportación que necesita la pantalla de
 * Factura E: países destino, unidades de medida, incoterms, idiomas y la
 * cotización del dólar vigente en el portal.
 */
final class ObtenerParametrosExportacion
{
    public function __construct(private readonly ExportacionParametrosReader $parametros)
    {
    }

    /** @return array{countries:list<array{codigo:string,descripcion:string}>,units:list<array{codigo:string,descripcion:string}>,incoterms:list<array{codigo:string,descripcion:string}>,languages:list<array{codigo:string,descripcion:string}>,dol_quotation:string} */
    public function execute(ActorContext $actor): array
    {
        $companyId = FacturacionAccess::emit($actor);
        $parametros = $this->parametros->parameters($companyId);

        return [
            'countries' => $parametros->countries,
            'units' => $parametros->units,
            'incoterms' => $parametros->incoterms,
            'languages' => $parametros->languages,
            'dol_quotation' => $parametros->dolQuotation,
        ];
    }
}
