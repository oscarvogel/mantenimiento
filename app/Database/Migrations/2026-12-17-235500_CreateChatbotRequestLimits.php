<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateChatbotRequestLimits extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'empresa_id' => ['type' => 'INT', 'unsigned' => true],
            'usuario_id' => ['type' => 'INT', 'unsigned' => true],
            'minuto' => ['type' => 'BIGINT', 'unsigned' => true],
            'solicitudes' => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addKey(['empresa_id', 'usuario_id'], true);
        $this->forge->createTable('chatbot_limites');
    }

    public function down(): void
    {
        $this->forge->dropTable('chatbot_limites');
    }
}
