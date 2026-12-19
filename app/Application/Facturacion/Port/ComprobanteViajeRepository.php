<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\TramoFacturable;

/**
 * Persistencia propia de Facturación para el vínculo comprobante ↔ tramo.
 *
 * Todas las operaciones se filtran por `empresa_id`. El único
 * (`empresa_id`, `tramo_id`) es la garantía final de que un tramo no se
 * factura dos veces.
 */
interface ComprobanteViajeRepository
{
    /**
     * Vincula los tramos al comprobante. Es idempotente para el mismo
     * comprobante (un reintento con la misma referencia no duplica filas) y
     * falla si un tramo ya pertenece a otro comprobante.
     *
     * `importe_facturado` guarda el neto (escala 2) del flete del tramo en la
     * moneda del comprobante: en `PES` el equivalente en pesos
     * (`flete_facturacion_ars`), en `DOL`/`EUR` el flete del tramo en su
     * propia moneda. Nunca el importe editado en pantalla.
     *
     * @param list<TramoFacturable> $tramos
     */
    public function vincular(int $companyId, int $comprobanteId, array $tramos, string $monedaComprobante): void;

    /** Libera los vínculos de un comprobante que quedó rechazado o con error. Devuelve las filas borradas. */
    public function liberarPorComprobante(int $companyId, int $comprobanteId): int;

    /**
     * Estado del comprobante vinculado a cada tramo. Los tramos sin vínculo no
     * aparecen en el resultado.
     *
     * @param list<int> $tramoIds
     * @return array<int, EstadoTramoFacturado> indexado por id de tramo
     */
    public function estadoPorTramos(int $companyId, array $tramoIds): array;

    /**
     * Vínculos de un comprobante, para la ficha de la factura.
     *
     * @return list<array{viaje_id:int, tramo_id:int, cliente_id:int, importe_facturado:string}>
     */
    public function porComprobante(int $companyId, int $comprobanteId): array;
}
