<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Catálogo de conceptos de costo de mantenimiento por empresa.
 *
 * Es el catálogo que permite cerrar una OT sin escribir importes a mano: cada concepto
 * declara a qué categoría del costo de la orden aporta (mano de obra, repuestos u otros)
 * y cuánto vale. La OT guarda un snapshot del concepto y del importe aplicado, de modo
 * que un cambio posterior de tarifa no altera órdenes ya cerradas.
 *
 * Los importes son `DECIMAL`, nunca punto flotante. La moneda es ARS: la especificación
 * (§16.9) asume pesos para los costos de la primera versión.
 */
final class CreateCostosConceptos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 120],
            'categoria' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'OTRO'],
            'unidad' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'UNIDAD'],
            'importe_unitario' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
            'permite_editar_importe' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'updated_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['empresa_id', 'nombre'], 'uq_costos_conceptos_nombre');
        $this->forge->addUniqueKey(['empresa_id', 'id'], 'uq_costos_conceptos_empresa_id');
        $this->forge->addKey(['empresa_id', 'categoria', 'activo'], false, false, 'idx_costos_conceptos_categoria');
        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', 'fk_costos_conceptos_empresa');
        $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'RESTRICT', 'SET NULL', 'fk_costos_conceptos_created_by');
        $this->forge->addForeignKey('updated_by', 'usuarios', 'id', 'RESTRICT', 'SET NULL', 'fk_costos_conceptos_updated_by');
        $this->forge->createTable('costos_conceptos');
    }

    public function down(): void
    {
        $this->forge->dropTable('costos_conceptos', true);
    }
}
