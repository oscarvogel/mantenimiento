<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Plantilla de conceptos de costo por tipo de servicio.
 *
 * Es lo que hace que el cierre de una OT preventiva sea breve: la orden ya conoce su
 * `tipo_servicio_id`, y con esta tabla llega al cierre con los conceptos y las cantidades
 * precargados. El operador confirma, ajusta o quita; no tiene que escribir un importe.
 *
 * `tipos_servicio` se referencia por ID y no por empresa porque su `empresa_id` es
 * nullable desde la unificación del catálogo; la pertenencia se valida en el caso de uso.
 */
final class CreateTipoServicioCostosConceptos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'tipo_servicio_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'concepto_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'cantidad' => ['type' => 'DECIMAL', 'constraint' => '10,3', 'default' => 1],
            'orden' => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['tipo_servicio_id', 'concepto_id'], 'uq_tipo_servicio_concepto');
        $this->forge->addKey(['empresa_id', 'tipo_servicio_id', 'orden'], false, false, 'idx_tipo_servicio_conceptos');
        $this->forge->addForeignKey(['empresa_id', 'concepto_id'], 'costos_conceptos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', 'fk_tipo_servicio_conceptos_concepto');
        $this->forge->addForeignKey('tipo_servicio_id', 'tipos_servicio', 'id', 'RESTRICT', 'RESTRICT', 'fk_tipo_servicio_conceptos_servicio');
        $this->forge->createTable('tipo_servicio_costos_conceptos');
    }

    public function down(): void
    {
        $this->forge->dropTable('tipo_servicio_costos_conceptos', true);
    }
}
