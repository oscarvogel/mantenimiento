<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Enlaces públicos efímeros que el chofer recibe por WhatsApp para subir la
 * foto del comprobante de vencimiento. Solo se guarda el hash SHA-256 del
 * token (y su versión cifrada para poder reutilizar el enlace vigente de la
 * misma entrega); el token plano viaja únicamente en el mensaje.
 */
final class CreateExpirationPublicLinks extends Migration
{
    public function up(): void
    {
        if ($this->db->tableExists('vencimiento_enlaces_publicos')) {
            return;
        }

        $this->forge->addField([
            'id' => ['type' => 'BIGINT', 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'unsigned' => true],
            'empleado_id' => ['type' => 'INT', 'unsigned' => true],
            'clave_entrega' => ['type' => 'VARCHAR', 'constraint' => 255],
            'token_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'token_cifrado' => ['type' => 'TEXT', 'null' => true],
            'expira_at' => ['type' => 'DATETIME'],
            'revocado_at' => ['type' => 'DATETIME', 'null' => true],
            'usado_at' => ['type' => 'DATETIME', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('token_hash');
        $this->forge->addKey(['empresa_id', 'empleado_id', 'expira_at'], false, false, 'idx_exp_public_links_driver');
        $this->forge->addKey(['clave_entrega'], false, false, 'idx_exp_public_links_delivery');
        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('empleado_id', 'empleados', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('vencimiento_enlaces_publicos', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('vencimiento_enlaces_publicos', true);
    }
}
