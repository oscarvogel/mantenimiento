<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Confirmation;

use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmationStore;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;
use Throwable;

final class CodeIgniterConfirmationStore implements ConfirmationStore
{
    private const TABLE = 'chatbot_confirmaciones';

    public function __construct(private readonly BaseConnection $db) {}

    public function transaction(callable $operation): mixed
    {
        // El coordinador debe ser dueño del commit físico. Un rollback anidado de
        // CI4 solo reduce el nivel y podría dejar cambios pendientes de commit.
        if ($this->db->transDepth !== 0 || ! $this->db->transStatus() || ! $this->db->transBegin()) {
            throw new RuntimeException('No se pudo iniciar la transacción del asistente.');
        }

        try {
            $result = $operation();
            if ($this->db->transDepth !== 1 || ! $this->db->transStatus() || ! $this->db->transCommit()) {
                throw new RuntimeException('No se pudo confirmar la operación del asistente.');
            }

            return $result;
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0) {
                if (! $this->db->transRollback()) {
                    throw new RuntimeException('Falló la reversión de la operación del asistente.', 0, $e);
                }
            }
            throw $e;
        }
    }

    public function insert(array $proposal): void
    {
        $this->requireTransaction();
        if (! $this->ownsScope($proposal)) {
            throw ConfirmationError::unavailable();
        }
        if (! $this->db->table(self::TABLE)->insert($proposal) || $this->db->affectedRows() !== 1) {
            throw new RuntimeException('No se pudo registrar la propuesta.');
        }
    }

    public function lock(string $id, int $companyId, int $actorId): ?array
    {
        $this->requireTransaction();
        $table = $this->db->prefixTable(self::TABLE);
        $sql = "SELECT * FROM {$table} WHERE confirmation_id = ? AND empresa_id = ? AND actor_id = ?";
        if ($this->db->DBDriver === 'MySQLi') {
            $sql .= ' FOR UPDATE';
        }
        $result = $this->db->query($sql, [$id, $companyId, $actorId]);
        if ($result === false) {
            throw new RuntimeException('No se pudo bloquear la propuesta.', (int) $this->db->error()['code']);
        }
        $row = $result->getRowArray();
        if ($row === null || ! hash_equals($row['confirmation_id'], $id) || ! $this->ownsScope($row)) {
            return null;
        }
        foreach (['empresa_id', 'actor_id', 'sucursal_id', 'conversacion_id'] as $field) {
            $row[$field] = (int) $row[$field];
        }

        return $row;
    }

    public function save(array $proposal): void
    {
        $this->requireTransaction();
        $updated = $this->db->table(self::TABLE)->where([
            'confirmation_id' => $proposal['confirmation_id'],
            'empresa_id' => $proposal['empresa_id'],
            'actor_id' => $proposal['actor_id'],
            'idempotency_key' => $proposal['idempotency_key'],
            'estado' => 'PENDIENTE',
        ])->update(['estado' => $proposal['estado'], 'resultado' => $proposal['resultado']]);

        if (! $updated || $this->db->affectedRows() !== 1) {
            throw new RuntimeException('No se pudo conservar el resultado de la propuesta.');
        }
    }

    /** @param array<string, int|string|null> $row */
    private function ownsScope(array $row): bool
    {
        // El bloqueo compartido permite confirmar otras propuestas en la misma
        // empresa e impide una baja o reasignación mientras se ejecuta esta.
        $sql = $this->db->table('conversaciones c')
            ->select('c.id')
            ->join('usuarios u', 'u.id = c.usuario_id AND u.empresa_id = c.empresa_id')
            ->join('sucursales s', 's.empresa_id = c.empresa_id')
            ->join('empresas e', 'e.id = c.empresa_id')
            ->where([
                'c.id' => $row['conversacion_id'],
                'c.usuario_id' => $row['actor_id'],
                'c.empresa_id' => $row['empresa_id'],
                's.id' => $row['sucursal_id'],
                'u.activo' => 1, 'u.deleted_at' => null, 'u.es_superadmin' => 0,
                's.estado' => 1, 's.deleted_at' => null,
                'e.estado' => 1, 'e.deleted_at' => null, 'e.ia_habilitada' => 1,
            ])->getCompiledSelect();
        if ($this->db->DBDriver === 'MySQLi') {
            $sql .= ' LOCK IN SHARE MODE';
        }

        return $this->db->query($sql)->getRowArray() !== null;
    }

    private function requireTransaction(): void
    {
        if ($this->db->transDepth !== 1 || ! $this->db->transStatus()) {
            throw new RuntimeException('La confirmación requiere una transacción activa.');
        }
    }
}
