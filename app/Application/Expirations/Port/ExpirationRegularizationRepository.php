<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

use App\Domain\Expirations\ExpirationRegularization;

interface ExpirationRegularizationRepository
{
    public function hasPending(int $companyId, int $expirationId): bool;

    public function createPending(ExpirationRegularization $regularization): int;

    public function reject(int $companyId, int $regularizationId, int $reviewerUserId, string $reason, string $reviewedAt): void;

    public function approve(int $companyId, int $regularizationId, int $reviewerUserId, string $reviewedAt): void;

    public function addAttachment(int $companyId, int $regularizationId, string $storedPath, string $originalName, string $mimeType, int $sizeBytes): int;

    /**
     * Contexto completo de una regularización para revisarla: propuesta,
     * vencimiento referenciado (vigente al momento de la propuesta), tipo,
     * equipo y chofer. Null si no pertenece a la empresa.
     *
     * @return array<string, mixed>|null
     */
    public function findReviewContext(int $companyId, int $regularizationId): ?array;

    /**
     * Regularizaciones PENDIENTE de vencimientos de EQUIPO de la empresa, para
     * la pantalla del responsable. $branchIds null = todas las sucursales.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string, mixed>>
     */
    public function listPendingEquipment(int $companyId, ?array $branchIds): array;
}
