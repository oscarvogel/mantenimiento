<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Conexión de cada empresa con la API de facturación del Portal Vogel
 * (especificación §5.14).
 *
 * Una fila por empresa: URL base del portal, ambiente (homologacion o
 * produccion), la API key cifrada con el `encrypter` de esta instalación y
 * el timeout de las llamadas. La clave nunca se guarda en texto plano.
 */
final class CreateFacturacionConexiones extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'base_url' => ['type' => 'VARCHAR', 'constraint' => 255],
            'ambiente' => ['type' => 'VARCHAR', 'constraint' => 20],
            'api_key_cifrada' => ['type' => 'TEXT'],
            'timeout_segundos' => ['type' => 'INT', 'constraint' => 11, 'default' => 60],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('empresa_id', 'uq_facturacion_conexiones_empresa');

        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_facturacion_conexiones_empresa'));

        $this->forge->createTable('facturacion_conexiones', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('facturacion_conexiones', true);
    }

    /**
     * SQLite no acepta nombres de foreign key; MySQL sí, y el nombre hace
     * legible el error cuando una restricción salta.
     */
    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
