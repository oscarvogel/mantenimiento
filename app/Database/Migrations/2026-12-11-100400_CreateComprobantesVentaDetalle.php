<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Renglones del comprobante de venta (especificación §5.14).
 *
 * `comprobante_id` es el dueño del renglón: se borra en cascada con el
 * encabezado. `alicuota_iva_id` apunta al catálogo de alícuotas de la empresa
 * y `equipo_id` asocia el renglón a la unidad para el informe de ingresos por
 * unidad; ambos son opcionales.
 */
final class CreateComprobantesVentaDetalle extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'comprobante_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'secuencia' => ['type' => 'INT', 'constraint' => 11],
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 255],
            'cantidad' => ['type' => 'DECIMAL', 'constraint' => '18,4'],
            'precio_unitario' => ['type' => 'DECIMAL', 'constraint' => '18,4'],
            'importe' => ['type' => 'DECIMAL', 'constraint' => '18,2'],
            'alicuota_iva_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'equipo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['comprobante_id', 'secuencia'], 'uq_comprobantes_venta_detalle_secuencia');
        $this->forge->addForeignKey('comprobante_id', 'comprobantes_venta', 'id', 'CASCADE', 'RESTRICT', $this->fk('fk_comprobantes_venta_detalle_comprobante'));
        $this->forge->addForeignKey('alicuota_iva_id', 'facturacion_referencias_contables', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_comprobantes_venta_detalle_alicuota'));
        $this->forge->addForeignKey('equipo_id', 'equipos', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_comprobantes_venta_detalle_equipo'));

        $this->forge->createTable('comprobantes_venta_detalle', true);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('comprobantes_venta_detalle')) {
            return;
        }
        if ($this->db->table('comprobantes_venta_detalle')->countAllResults() > 0) {
            throw new RuntimeException('Ya hay renglones de comprobantes: no se revierte el esquema de facturación.');
        }

        $this->forge->dropTable('comprobantes_venta_detalle', true);
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
