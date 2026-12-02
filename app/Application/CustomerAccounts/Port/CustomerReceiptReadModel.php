<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts\Port;

use App\Application\CustomerAccounts\ReceiptFilters;

interface CustomerReceiptReadModel
{
    /**
     * Listado paginado con búsqueda por cliente, número y referencia, y filtros
     * por fecha, estado, medio y moneda.
     *
     * @param list<int>|null $branchIds
     * @return array{
     *     rows:list<array<string,mixed>>,
     *     total:int,
     *     totals:list<array<string,mixed>>,
     *     pagination:array{page:int,perPage:int,total:int,totalPages:int}
     * }
     */
    public function list(int $companyId, ?array $branchIds, ReceiptFilters $filters): array;

    /**
     * Detalle completo: cabecera con importes por moneda, empresa, cliente,
     * medios con su cheque y el estado del cobro, imputaciones y adjuntos.
     *
     * @param list<int>|null $branchIds
     * @return array<string,mixed>|null
     */
    public function detail(int $companyId, ?array $branchIds, int $receiptId): ?array;

    /**
     * Datos para el formulario: cliente, sucursales habilitadas, documentos
     * con saldo en su moneda y recibos con importe disponible para imputar.
     *
     * @param list<int>|null $branchIds
     * @return array<string,mixed>|null
     */
    public function formData(int $companyId, ?array $branchIds, int $customerId): ?array;

    /**
     * Recibos del cliente, los más recientes primero, con lo cobrado,
     * acreditado, pendiente, imputado y disponible por moneda.
     *
     * @return list<array<string,mixed>>
     */
    public function customerReceipts(int $companyId, int $customerId): array;

    /**
     * Recibos confirmados del cliente con crédito disponible para imputar.
     *
     * @return list<array<string,mixed>>
     */
    public function availableAdvances(int $companyId, int $customerId): array;

    /** @return array<string,mixed>|null */
    public function attachment(int $companyId, int $receiptId, int $attachmentId): ?array;
}
