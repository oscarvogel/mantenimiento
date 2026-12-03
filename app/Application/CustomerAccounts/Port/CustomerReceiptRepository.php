<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts\Port;

use App\Domain\CustomerAccounts\CustomerReceipt;
use DateTimeImmutable;

/**
 * Persistencia del recibo como documento (#536): cabecera, medios, cheques,
 * imputaciones pedidas por el borrador, numeración y adjuntos.
 *
 * No escribe en el libro de la cuenta corriente: cada medio confirmado es un
 * cobro del libro de cobranzas (#588, `CustomerPaymentLedger`) y acá solo se
 * guarda el vínculo (`pago_id`).
 */
interface CustomerReceiptRepository
{
    public function customerExists(int $companyId, int $customerId): bool;

    /** @param list<int>|null $branchIds */
    public function branchInScope(int $companyId, int $branchId, ?array $branchIds): bool;

    /** Guarda el borrador con sus medios, cheques e imputaciones pedidas. */
    public function createDraft(int $companyId, CustomerReceipt $receipt, int $userId, DateTimeImmutable $now): int;

    /** @return array<string,mixed>|null Cabecera bloqueada para operar. */
    public function findForUpdate(int $companyId, int $receiptId): ?array;

    /**
     * Medios bloqueados, con su cheque y, si ya es un cobro, el estado del cobro
     * (`pago_estado`) y lo que ya tiene imputado en su moneda (`imputado_original`).
     *
     * @return list<array<string,mixed>>
     */
    public function instrumentsForUpdate(int $companyId, int $receiptId): array;

    /** @return array<string,mixed>|null */
    public function instrumentForUpdate(int $companyId, int $receiptId, int $instrumentId): ?array;

    /**
     * Imputaciones que el borrador pidió y todavía no se aplicaron.
     *
     * @return list<array{id:int,cargo_id:int,moneda:string,importe_original:string}>
     */
    public function pendingImputations(int $companyId, int $receiptId): array;

    /**
     * Moneda y estado de los documentos del cliente, para expresar cada
     * imputación en la moneda del documento.
     *
     * @param list<int> $chargeIds
     * @return array<int,array{moneda:string,estado:string,sentido:string}>
     */
    public function chargeCurrencies(int $companyId, int $customerId, array $chargeIds): array;

    public function nextNumber(int $companyId, int $branchId, string $series): int;

    public function markConfirmed(int $companyId, int $receiptId, int $number, DateTimeImmutable $now, int $userId): void;

    /** El medio queda representado por ese cobro del libro. */
    public function linkInstrumentPayment(int $companyId, int $instrumentId, int $paymentId): void;

    public function markImputationsApplied(int $companyId, int $receiptId, DateTimeImmutable $now): void;

    /** Anula la cabecera, los cheques en cartera y las imputaciones pendientes. Los cobros los revierte el libro. */
    public function markAnnulled(int $companyId, int $receiptId, string $reason, DateTimeImmutable $now, int $userId): void;

    /** La transferencia quedó verificada (o el eCheq aceptado). */
    public function markInstrumentAccredited(int $companyId, int $instrumentId, DateTimeImmutable $now): void;

    /** Descarta un borrador: no tiene cobros ni asientos que conservar. */
    public function discardDraft(int $companyId, int $receiptId): void;

    /** @return list<string> Rutas privadas de los adjuntos del recibo. */
    public function attachmentPaths(int $companyId, int $receiptId): array;

    public function addAttachment(
        int $companyId,
        int $receiptId,
        ?int $instrumentId,
        string $originalName,
        string $storedName,
        string $privatePath,
        string $mimeType,
        int $size,
        ?string $description,
        int $userId,
        DateTimeImmutable $now,
    ): int;

    /** @return array<string,mixed>|null */
    public function findAttachment(int $companyId, int $receiptId, int $attachmentId): ?array;

    public function receiptExistsForCompany(int $companyId, int $receiptId): bool;

    /** @return array{sucursal_id:int,estado:string}|null */
    public function receiptScope(int $companyId, int $receiptId): ?array;

    public function instrumentBelongsToReceipt(int $companyId, int $receiptId, int $instrumentId): bool;
}
