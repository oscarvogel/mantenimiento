<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Persistence;

use App\Application\Chatbot\Port\DraftStore;
use CodeIgniter\Database\BaseConnection;

final readonly class CodeIgniterDraftStore implements DraftStore
{
    public function __construct(private BaseConnection $db) {}

    public function active(int $company, int $user): array
    {
        return $this->db->table('chatbot_borradores b')
            ->select('b.id, b.conversacion_id, b.contenido, b.estado, b.revision, b.updated_at')
            ->join('conversaciones c', 'c.id = b.conversacion_id AND c.empresa_id = b.empresa_id AND c.usuario_id = b.usuario_id')
            ->where(['b.empresa_id' => $company, 'b.usuario_id' => $user])
            ->whereIn('b.estado', ['borrador', 'pendiente'])
            ->orderBy('b.updated_at', 'DESC')->orderBy('b.id', 'DESC')->get()->getResultArray();
    }

    public function save(int $company, int $user, int $conversation, string $text, string $state, int $id, int $revision): bool
    {
        $scope = ['empresa_id' => $company, 'usuario_id' => $user, 'conversacion_id' => $conversation];
        $values = ['estado' => $state, 'revision' => $revision + 1, 'updated_at' => gmdate('Y-m-d H:i:s')];
        $table = $this->db->table('chatbot_borradores');
        if ($state !== 'archivado') {
            $values['contenido'] = $text;
        }
        if ($id === 0) {
            return $table->insert($scope + $values);
        }

        return $table->where($scope + ['id' => $id, 'revision' => $revision])
            ->where('estado !=', 'archivado')->update($values) && $this->db->affectedRows() === 1;
    }
}
