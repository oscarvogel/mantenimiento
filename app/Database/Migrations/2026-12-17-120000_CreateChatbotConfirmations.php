<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class CreateChatbotConfirmations extends Migration
{
    public function up(): void
    {
        $id = ['type' => 'INT', 'unsigned' => true];
        $digest = ['type' => 'CHAR', 'constraint' => 64];
        $name = ['type' => 'VARCHAR', 'constraint' => 100];

        // La ejecución y su resultado comparten la fila que se bloquea al confirmar.
        // LONGTEXT conserva los bytes del JSON canónico incluso con MySQL.
        $this->forge->addField([
            'confirmation_id' => $digest,
            'empresa_id' => $id,
            'actor_id' => $id,
            'sucursal_id' => $id,
            'conversacion_id' => $id,
            'capacidad' => $name,
            'version' => $name,
            'permiso' => $name,
            'argumentos' => ['type' => 'LONGTEXT'],
            'hash_argumentos' => $digest,
            'estado_entidad' => $digest,
            'estado' => ['type' => 'VARCHAR', 'constraint' => 16],
            'idempotency_key' => $digest,
            'resultado' => ['type' => 'LONGTEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            'expires_at' => ['type' => 'DATETIME'],
        ]);
        $this->forge->addPrimaryKey('confirmation_id');
        $this->forge->addUniqueKey(['empresa_id', 'actor_id', 'idempotency_key'], 'uq_chatbot_confirmacion_ejecucion');
        $this->forge->addKey(['conversacion_id', 'estado', 'expires_at']);
        $this->forge->addForeignKey('conversacion_id', 'conversaciones', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('actor_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey(['empresa_id', 'sucursal_id'], 'sucursales', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('chatbot_confirmaciones', false, $this->db->DBDriver === 'MySQLi' ? ['ENGINE' => 'InnoDB'] : []);
    }

    public function down(): void
    {
        if ($this->db->table('chatbot_confirmaciones')->countAllResults() !== 0) {
            throw new \RuntimeException('No se puede eliminar el historial de confirmaciones del asistente.');
        }
        $this->forge->dropTable('chatbot_confirmaciones');
    }
}
