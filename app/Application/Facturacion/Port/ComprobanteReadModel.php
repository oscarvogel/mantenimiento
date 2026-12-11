<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ComprobanteFilters;

/**
 * Contrato de lectura de las pantallas de Facturación (listado, ficha,
 * autocomplete de clientes y catálogo de alícuotas).
 *
 * Es un read model: no reconstituye el agregado ni recalcula importes
 * históricos. Devuelve datos listos para la pantalla, siempre filtrados por
 * `empresa_id`. Un comprobante o un cliente de otra empresa se comporta como
 * inexistente.
 */
interface ComprobanteReadModel
{
    /**
     * @return array{
     *     rows: list<array<string,mixed>>,
     *     pagination: array{page:int, perPage:int, total:int, totalPages:int}
     * }
     */
    public function list(int $companyId, ComprobanteFilters $filters): array;

    /** @return array<string,mixed>|null */
    public function find(int $companyId, int $comprobanteId): ?array;

    /**
     * @return list<array{
     *     id:int,
     *     nombre:string,
     *     documento:?string,
     *     tipo_documento:?int,
     *     condicion_iva_id:?int,
     *     puede_facturar:bool
     * }>
     */
    public function searchClientes(int $companyId, string $term, int $limit = 20): array;

    /** @return array<string,mixed>|null */
    public function cliente(int $companyId, int $clienteId): ?array;

    /**
     * @return list<array{id:int, codigo_arca:int, nombre:string, porcentaje:string}>
     */
    public function alicuotas(int $companyId): array;

    /** @return array{id:int, codigo_arca:int, nombre:string, porcentaje:string}|null */
    public function alicuota(int $companyId, int $alicuotaId): ?array;
}
