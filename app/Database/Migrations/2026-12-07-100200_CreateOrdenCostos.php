<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Snapshot de los costos aplicados a una orden de trabajo.
 *
 * Cada fila congela el concepto, su nombre, la cantidad, el importe unitario y el importe
 * resultante. Un cambio posterior del catálogo no reescribe la historia: la orden cerrada
 * conserva lo que se le aplicó. `origen_precio` distingue el importe que salió de la lista
 * del que el operador ajustó o informó a mano, para que gerencia no presente un precio de
 * lista como si fuera el gasto real.
 *
 * `ordenes_trabajo.costo_sin_monto_motivo` cierra el cero ambiguo: la orden que se cierra
 * sin ningún costo deja escrito por qué, y deja de ser indistinguible de una orden que
 * salió gratis.
 */
final class CreateOrdenCostos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'orden_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'concepto_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'categoria' => ['type' => 'VARCHAR', 'constraint' => 20],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 120],
            'cantidad' => ['type' => 'DECIMAL', 'constraint' => '10,3', 'default' => 1],
            'importe_unitario' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
            'importe' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'origen_precio' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'INFORMADO'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['empresa_id', 'orden_id'], false, false, 'idx_orden_costos_orden');
        $this->forge->addForeignKey(['empresa_id', 'orden_id'], 'ordenes_trabajo', ['empresa_id', 'id'], 'RESTRICT', 'CASCADE', 'fk_orden_costos_orden');
        $this->forge->addForeignKey(['empresa_id', 'concepto_id'], 'costos_conceptos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', 'fk_orden_costos_concepto');
        $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'RESTRICT', 'SET NULL', 'fk_orden_costos_created_by');
        $this->forge->createTable('orden_costos');

        $this->forge->addColumn('ordenes_trabajo', [
            'costo_sin_monto_motivo' => [
                'type' => 'VARCHAR',
                'constraint' => 255,
                'null' => true,
                'after' => 'costo_total',
            ],
        ]);
    }

    public function down(): void
    {
        if ($this->db->fieldExists('costo_sin_monto_motivo', 'ordenes_trabajo')) {
            $this->forge->dropColumn('ordenes_trabajo', 'costo_sin_monto_motivo');
        }
        $this->forge->dropTable('orden_costos', true);
    }
}
