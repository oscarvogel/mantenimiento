<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Alícuotas de IVA por empresa (especificación §5.14).
 *
 * `codigo_arca` es el código que viaja en la autorización; `porcentaje` se
 * guarda como DECIMAL para que el cálculo de netos no dependa de punto
 * flotante. La semilla de los códigos estándar vive en
 * `FacturacionReferenciasContablesSeeder`.
 */
final class CreateFacturacionReferenciasContables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'codigo_arca' => ['type' => 'INT', 'constraint' => 11],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 100],
            'porcentaje' => ['type' => 'DECIMAL', 'constraint' => '6,3'],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['empresa_id', 'codigo_arca'], 'uq_facturacion_referencias_empresa_codigo');
        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_facturacion_referencias_empresa'));

        $this->forge->createTable('facturacion_referencias_contables', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('facturacion_referencias_contables', true);
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}