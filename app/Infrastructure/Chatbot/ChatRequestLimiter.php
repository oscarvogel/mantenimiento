<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot;

use App\Application\Chatbot\Port\ChatClock;
use App\Application\Identity\ActorContext;
use CodeIgniter\Database\BaseConnection;
use RuntimeException;

final readonly class ChatRequestLimiter
{
    public function __construct(
        private BaseConnection $db,
        private ChatClock $clock,
        private int $perUser,
        private int $perCompany,
    ) {
    }

    public function allow(ActorContext $actor): bool
    {
        $company = $actor->companyId();
        if ($company === null || $actor->isSuperAdmin()) {
            return false;
        }

        $minute = intdiv($this->clock->now()->getTimestamp(), 60);
        // El usuario 0 es el contador agregado. Una ráfaga ya bloqueada por
        // usuario no debe consumir el cupo de los otros operadores.
        return $this->take($company, $actor->userId(), $minute, $this->perUser)
            && $this->take($company, 0, $minute, $this->perCompany);
    }

    private function take(int $company, int $user, int $minute, int $limit): bool
    {
        $table = $this->db->prefixTable('chatbot_limites');
        $insert = "INSERT INTO {$table} (empresa_id, usuario_id, minuto, solicitudes) VALUES (?, ?, ?, 0)";
        $insert .= $this->db->DBDriver === 'SQLite3'
            ? ' ON CONFLICT(empresa_id, usuario_id) DO NOTHING'
            : ' ON DUPLICATE KEY UPDATE minuto = minuto';
        if (! $this->db->query($insert, [$company, $user, $minute])) {
            throw new RuntimeException('No se pudo iniciar el control de solicitudes.');
        }

        // Sólo el UPDATE condicional concede cupo. No hay lectura previa
        // del contador, ni una fila nueva por cada minuto de actividad.
        $updated = $this->db->query(
            "UPDATE {$table} SET solicitudes = CASE WHEN minuto < ? THEN 1 ELSE solicitudes + 1 END, minuto = ?
             WHERE empresa_id = ? AND usuario_id = ? AND (minuto < ? OR (minuto = ? AND solicitudes < ?))",
            [$minute, $minute, $company, $user, $minute, $minute, max(1, $limit)],
        );
        if (! $updated) {
            throw new RuntimeException('No se pudo verificar el límite de solicitudes.');
        }

        return $this->db->affectedRows() === 1;
    }
}
