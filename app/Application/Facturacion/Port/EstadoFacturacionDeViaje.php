<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\EstadoTramoFacturado;

/**
 * Contrato de lectura que responde Facturación y consume Viajes: qué
 * comprobante facturó cada tramo y cuántos tramos de un viaje están
 * autorizados o pendientes.
 *
 * Vive en el `Application` de Facturación porque es Facturación quien expone
 * el estado de sus comprobantes; el adaptador
 * (`CodeIgniterEstadoFacturacionDeViaje`) lee solo las tablas de Facturación
 * (`comprobantes_venta_viajes` y `comprobantes_venta`). El agregado del viaje
 * (sin facturar, parcial, facturado, en proceso, no facturable) es una regla
 * de Viajes y vive en `EstadoFacturacionDeViajeResumen`: el adaptador no la
 * decide.
 */
interface EstadoFacturacionDeViaje
{
    /**
     * @param list<int> $tramoIds
     * @return array<int, EstadoTramoFacturado> indexado por id de tramo; los tramos sin vínculo no aparecen
     */
    public function porTramos(int $companyId, array $tramoIds): array;

    /**
     * Cantidad de tramos autorizados y pendientes por viaje, para el indicador
     * del listado sin abrir cada viaje.
     *
     * @param list<int> $viajeIds
     * @return array<int, array{autorizados:int, pendientes:int}> indexado por id de viaje
     */
    public function resumenPorViajes(int $companyId, array $viajeIds): array;
}
