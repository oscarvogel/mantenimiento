<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateChatbotDrafts extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'INT', 'unsigned' => true];
        $this->forge->addField([
            'id' => $id + ['auto_increment' => true],
            'empresa_id' => $id,
            'usuario_id' => $id,
            'conversacion_id' => $id,
            'contenido' => ['type' => 'TEXT'],
            'estado' => ['type' => 'VARCHAR', 'constraint' => 12],
            'revision' => $id,
            'updated_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['empresa_id', 'usuario_id', 'estado', 'updated_at']);
        foreach (['empresa_id' => 'empresas', 'usuario_id' => 'usuarios', 'conversacion_id' => 'conversaciones'] as $column => $table) {
            $this->forge->addForeignKey($column, $table, 'id', 'RESTRICT', 'RESTRICT');
        }
        $this->forge->createTable('chatbot_borradores');
    }

    public function down(): void
    {
        if ($this->db->table('chatbot_borradores')->countAllResults()) {
            throw new \RuntimeException('Hay borradores guardados. Se conserva su historial.');
        }
        $this->forge->dropTable('chatbot_borradores');
    }
}
