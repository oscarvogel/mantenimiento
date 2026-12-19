<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

use App\Domain\Expirations\ExpirationSubjectType;

/**
 * Escritura de versiones de vencimientos para la aprobación de una
 * regularización. Debe invocarse dentro de la transacción del caso de uso.
 */
interface ExpirationVersionWriter
{
    /**
     * Fila del vencimiento bloqueada para la transacción en curso.
     *
     * @return array<string, mixed>|null
     */
    public function lockExpiration(int $companyId, int $expirationId): ?array;

    public function latestActiveExpirationId(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId): ?int;

    public function activeVersionExistsForDate(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId, string $expiresAtYmd, int $excludeExpirationId): bool;

    /** @param array<string, mixed> $fields columnas de vencimientos (sin id) */
    public function insertVersion(array $fields): int;

    public function reconcileActiveVersions(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId, ?int $actorUserId): void;

    public function versionIsActive(int $companyId, int $versionId): bool;
}
