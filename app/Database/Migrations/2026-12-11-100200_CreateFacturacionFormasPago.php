<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Formas de pago del comprobante (especificación §5.14).
 *
 * Catálogo por empresa: la descripción es la clave natural que ve el operador
 * y no se repite dentro de la misma empresa.
 */
final class CreateFacturacionFormasPago extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 100],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['empresa_id', 'descripcion'], 'uq_facturacion_formas_pago_empresa_descripcion');
        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_facturacion_formas_pago_empresa'));

        $this->forge->createTable('facturacion_formas_pago', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('facturacion_formas_pago', true);
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}