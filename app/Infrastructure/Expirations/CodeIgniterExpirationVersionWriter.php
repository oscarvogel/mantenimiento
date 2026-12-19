<?php

declare(strict_types=1);

namespace App\Infrastructure\Expirations;

use App\Application\Expirations\Port\ExpirationVersionWriter;
use App\Domain\Expirations\ExpirationSubjectType;
use CodeIgniter\Database\BaseConnection;

/**
 * Escritura de versiones de `vencimientos` para la aprobación de una
 * regularización. Reutiliza el reconciliador de versión activa existente:
 * deja activa solo la versión de fecha más lejana por empresa/tipo/sujeto.
 */
final class CodeIgniterExpirationVersionWriter implements ExpirationVersionWriter
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function lockExpiration(int $companyId, int $expirationId): ?array
    {
        // SQLite de tests no admite FOR UPDATE; en MySQL/MariaDB serializa.
        $sql = 'SELECT * FROM vencimientos WHERE id = ? AND empresa_id = ?';
        if ($this->database->DBDriver !== 'SQLite3') {
            $sql .= ' FOR UPDATE';
        }

        $row = $this->database->query($sql, [$expirationId, $companyId])->getRowArray();

        return $row === null ? null : $row;
    }

    public function latestActiveExpirationId(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId): ?int
    {
        $subjectField = $subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipo_id' : 'empleado_id';
        $row = $this->database->table('vencimientos')
            ->select('id')
            ->where('empresa_id', $companyId)
            ->where('tipo_vencimiento_id', $typeId)
            ->where($subjectField, $subjectId)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->orderBy('fecha_vencimiento', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }

    public function activeVersionExistsForDate(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId, string $expiresAtYmd, int $excludeExpirationId): bool
    {
        $subjectField = $subjectType === ExpirationSubjectType::EQUIPMENT ? 'equipo_id' : 'empleado_id';

        return $this->database->table('vencimientos')
            ->where('empresa_id', $companyId)
            ->where('tipo_vencimiento_id', $typeId)
            ->where($subjectField, $subjectId)
            ->where('fecha_vencimiento', $expiresAtYmd)
            ->where('activo', 1)
            ->where('id !=', $excludeExpirationId)
            ->where('deleted_at', null)
            ->countAllResults() > 0;
    }

    public function insertVersion(array $fields): int
    {
        $this->database->table('vencimientos')->insert($fields);

        return (int) $this->database->insertID();
    }

    public function reconcileActiveVersions(int $companyId, int $typeId, ExpirationSubjectType $subjectType, int $subjectId, ?int $actorUserId): void
    {
        (new CodeIgniterExpirationActiveVersionManager($this->database))->reconcile(
            $companyId,
            $typeId,
            $subjectType,
            $subjectId,
            $actorUserId,
        );
    }

    public function versionIsActive(int $companyId, int $versionId): bool
    {
        return $this->database->table('vencimientos')
            ->where('empresa_id', $companyId)
            ->where('id', $versionId)
            ->where('activo', 1)
            ->where('deleted_at', null)
            ->countAllResults() === 1;
    }
}
