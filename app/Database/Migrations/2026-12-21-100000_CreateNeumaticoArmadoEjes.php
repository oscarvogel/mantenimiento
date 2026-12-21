<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Configuración de ejes por equipo para la pantalla de Armado de Neumáticos.
 *
 * Una fila por eje del equipo (`tipo` SIMPLE o DOBLE). La configuración
 * vigente se reemplaza de forma atómica dentro de la transacción del caso de
 * uso; no se guarda historial de configuraciones. El único por
 * (empresa_id, equipo_id, eje) impide dos filas del mismo eje y sirve a la
 * vez como índice del equipo.
 */
final class CreateNeumaticoArmadoEjes extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'equipo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'eje' => ['type' => 'TINYINT', 'constraint' => 3, 'unsigned' => true],
            'tipo' => ['type' => 'VARCHAR', 'constraint' => 6],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['empresa_id', 'equipo_id', 'eje'], 'uq_neumatico_armado_ejes_equipo_eje');
        $this->forge->addForeignKey(['empresa_id', 'equipo_id'], 'equipos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_neumatico_armado_ejes_equipo'));
        $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_neumatico_armado_ejes_created_by'));
        $this->forge->addForeignKey('updated_by', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_neumatico_armado_ejes_updated_by'));
        $this->forge->createTable('neumatico_armado_ejes', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('neumatico_armado_ejes', true);
    }

    /**
     * SQLite no acepta nombres de foreign key; MySQL sí.
     */
    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
