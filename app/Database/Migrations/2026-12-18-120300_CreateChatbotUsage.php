<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

final class CreateChatbotUsage extends Migration
{
    public function up(): void
    {
        $int = ['type' => 'INT', 'unsigned' => true];
        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => $int,
            'usuario_id' => $int,
            'conversation_id' => $int,
            'created_at' => ['type' => 'DATETIME'],
            'status' => ['type' => 'VARCHAR', 'constraint' => 12],
            'provider' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'model' => ['type' => 'VARCHAR', 'constraint' => 191, 'null' => true],
            'tokens' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            'cost' => ['type' => 'DECIMAL', 'constraint' => '24,12', 'null' => true],
            'currency' => ['type' => 'CHAR', 'constraint' => 3, 'null' => true],
            'duration_ms' => $int + ['null' => true],
            'prompt_bytes' => $int + ['null' => true],
            'calls' => $int + ['null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['empresa_id', 'usuario_id', 'id']);
        $this->forge->createTable('chatbot_consumo');
    }

    public function down(): void
    {
        if ($this->db->table('chatbot_consumo')->countAllResults() > 0) {
            throw new RuntimeException('La reversión eliminaría el historial de consumo.');
        }
        $this->forge->dropTable('chatbot_consumo');
    }
}
