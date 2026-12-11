<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Historial append-only de estados y respuestas de ARCA (especificación §5.14).
 *
 * Es una traza: no tiene `updated_at` y no se actualiza ni se borra desde la
 * aplicación. Cada fila conserva el estado, el momento, el código y el detalle
 * que devolvió la autoridad de aplicación.
 */
final class CreateComprobantesVentaEstados extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'comprobante_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'estado' => ['type' => 'VARCHAR', 'constraint' => 20],
            'fecha' => ['type' => 'DATETIME'],
            'codigo' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'detalle' => ['type' => 'TEXT', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(['comprobante_id', 'fecha'], false, false, 'idx_comprobantes_venta_estados_historial');
        $this->forge->addForeignKey('comprobante_id', 'comprobantes_venta', 'id', 'CASCADE', 'RESTRICT', $this->fk('fk_comprobantes_venta_estados_comprobante'));

        $this->forge->createTable('comprobantes_venta_estados', true);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('comprobantes_venta_estados')) {
            return;
        }
        if ($this->db->table('comprobantes_venta_estados')->countAllResults() > 0) {
            throw new RuntimeException('Ya hay historial de comprobantes: no se revierte el esquema de facturación.');
        }

        $this->forge->dropTable('comprobantes_venta_estados', true);
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
