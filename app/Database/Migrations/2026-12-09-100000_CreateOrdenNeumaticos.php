<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Vínculo entre una orden de trabajo de gomería y el neumático que la originó
 * (especificación §5.12).
 *
 * La orden sigue viviendo en `ordenes_trabajo`: la gomería no es un circuito
 * paralelo. Esta tabla solo dice que una OT con origen `GOMERIA` se abrió por
 * un neumático concreto, para que la ficha del neumático pueda mostrar su
 * historial de gomería sin duplicar el ciclo de vida de la orden.
 *
 * Un envío genera exactamente una fila: el único (orden_id, neumatico_id)
 * frena el doble registro por reintentos o por hilos concurrentes.
 */
final class CreateOrdenNeumaticos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'orden_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'neumatico_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'motivo' => ['type' => 'VARCHAR', 'constraint' => 255],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['orden_id', 'neumatico_id'], 'uq_orden_neumaticos_orden_neumatico');
        $this->forge->addKey(['empresa_id', 'neumatico_id'], false, false, 'idx_orden_neumaticos_empresa_neumatico');

        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_orden_neumaticos_empresa'));
        $this->forge->addForeignKey('orden_id', 'ordenes_trabajo', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_orden_neumaticos_orden'));
        $this->forge->addForeignKey('neumatico_id', 'neumaticos', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_orden_neumaticos_neumatico'));
        $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_orden_neumaticos_created_by'));

        $this->forge->createTable('orden_neumaticos', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('orden_neumaticos', true);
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
