<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\TramoFacturable;

/**
 * Contrato de lectura que responde Viajes y consume Facturación.
 *
 * Devuelve, para un viaje o para un conjunto de ids, los tramos activos (no
 * anulados) con su cliente, sus datos fiscales, el flete de facturación en
 * pesos y si ya están vinculados a un comprobante. **No** esconde los tramos
 * bloqueados: los devuelve con `puedeFacturar = false` y `motivoBloqueo`, para
 * que la pantalla explique por qué no se pueden facturar.
 *
 * Reglas del contrato:
 * - Siempre se filtra por `empresa_id`; un tramo de otra empresa se comporta
 *   como inexistente.
 * - Solo tramos no anulados. Un tramo anulado no se factura nunca.
 * - `puedeFacturar` exige viaje no cancelado, tramo cerrado (`fecha_fin`),
 *   sin vínculo vigente, flete en pesos mayor a cero y cliente con datos
 *   fiscales válidos (`DocumentoFiscal` + condición de IVA).
 * - Un vínculo bloquea solo si el comprobante quedó `AUTORIZADO` o
 *   `PENDIENTE`. Un vínculo de un comprobante rechazado o con error no existe:
 *   la consulta de estado lo libera.
 */
interface TramoFacturableReader
{
    /**
     * Bloquea la fila del viaje en `viajes_operativos` para que la reserva de
     * tramos no compita con los casos de uso de Viajes.
     *
     * Debe ser la primera sentencia de la transacción. En SQLite no hay
     * `FOR UPDATE` y la consulta se ejecuta sin él.
     *
     * @param list<int>|null $branchIds null = todas las sucursales del actor; [] = ninguna
     * @return bool true si el viaje existe para la empresa y las sucursales autorizadas
     */
    public function bloquearViaje(int $companyId, int $viajeId, ?array $branchIds): bool;

    /**
     * @param list<int>|null $branchIds null = todas las sucursales del actor; [] = ninguna
     * @return array<int, TramoFacturable> indexado por id de tramo, ordenado por `orden`
     */
    public function tramosDeViaje(int $companyId, int $viajeId, ?array $branchIds = null): array;

    /**
     * Tramos por id, sin acotar por viaje. Lo usa la ficha del comprobante
     * para describir los tramos vinculados. A diferencia de `tramosDeViaje`,
     * resuelve también un tramo anulado después de facturarse: la ficha del
     * comprobante es histórica y no pierde la descripción.
     *
     * @param list<int> $tramoIds
     * @return array<int, TramoFacturable> indexado por id de tramo
     */
    public function porIds(int $companyId, array $tramoIds): array;
}
