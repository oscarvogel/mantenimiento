<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;

/**
 * Persistencia del agregado Comprobante: cabecera, renglones e historial de
 * estados.
 *
 * Todas las lecturas y escrituras se filtran por `empresa_id`. El historial
 * es append-only: solo se insertan los estados todavía sin identidad, nunca
 * se actualizan ni se borran.
 */
interface ComprobanteRepository
{
    public function findByExternalReference(int $companyId, string $externalReference): ?Comprobante;

    /** Debe invocarse dentro de una transacción cuando vaya a modificarse. */
    public function findForUpdate(int $companyId, int $comprobanteId): ?Comprobante;

    /** Persiste el borrador con sus renglones y el snapshot del emisor. */
    public function createDraft(Comprobante $comprobante, array $emisorSnapshot = []): int;

    /** Actualiza la cabecera y agrega las transiciones de estado nuevas. */
    public function save(Comprobante $comprobante): void;

    /**
     * Comprobantes en estado PENDIENTE cuya última transición a PENDIENTE es
     * estrictamente anterior al corte.
     *
     * @return list<array{empresa_id:int, comprobante_id:int}>
     */
    public function pendientesAnterioresA(DateTimeImmutable $corte, ?int $empresaId = null): array;
}
