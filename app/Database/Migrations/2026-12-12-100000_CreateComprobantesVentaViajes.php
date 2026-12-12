<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Vínculo entre un comprobante de venta y los tramos de viajes que factura
 * (H3c).
 *
 * Se factura **por tramo**: un renglón del comprobante por tramo y un vínculo
 * por tramo. El único (`empresa_id`, `tramo_id`) es la invariante que impide
 * facturar dos veces el mismo tramo; dos empresas pueden tener el mismo id de
 * tramo sin chocar, porque su scope es distinto. `importe_facturado` guarda el
 * neto en pesos del `flete_facturacion_ars` del tramo al emitir, no el importe
 * editado de la pantalla.
 *
 * Las claves foráneas de viaje, tramo y cliente son compuestas con
 * `empresa_id` porque las tres tablas exponen un único (`empresa_id`, `id`):
 * la base impide vincular un comprobante con un tramo de otra empresa aunque
 * un error de programación pase el id equivocado. La de `comprobante_id` es
 * simple (CASCADE) porque el comprobante es el dueño del vínculo y no expone
 * ese único compuesto.
 *
 * No se reutilizan `viajes_facturas` ni `viaje_factura_viaje`: son el
 * historial legacy importado, de solo lectura.
 */
final class CreateComprobantesVentaViajes extends Migration
{
    public function up(): void
    {
        if ($this->db->tableExists('comprobantes_venta_viajes')) {
            return;
        }

        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'comprobante_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'viaje_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'tramo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'cliente_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'importe_facturado' => ['type' => 'DECIMAL', 'constraint' => '18,2'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        // Un tramo se factura una sola vez por empresa y no se reemite.
        $this->forge->addUniqueKey(['empresa_id', 'tramo_id'], 'uq_comprobantes_venta_viajes_tramo');
        $this->forge->addKey(['empresa_id', 'viaje_id'], false, false, 'idx_comprobantes_venta_viajes_viaje');
        $this->forge->addKey('comprobante_id', false, false, 'idx_comprobantes_venta_viajes_comprobante');

        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_comprobantes_venta_viajes_empresa'));
        $this->forge->addForeignKey('comprobante_id', 'comprobantes_venta', 'id', 'CASCADE', 'CASCADE', $this->fk('fk_comprobantes_venta_viajes_comprobante'));
        $this->forge->addForeignKey(['empresa_id', 'viaje_id'], 'viajes_operativos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_comprobantes_venta_viajes_viaje'));
        $this->forge->addForeignKey(['empresa_id', 'tramo_id'], 'viaje_operativo_tramos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_comprobantes_venta_viajes_tramo'));
        $this->forge->addForeignKey(['empresa_id', 'cliente_id'], 'clientes', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_comprobantes_venta_viajes_cliente'));

        $this->forge->createTable('comprobantes_venta_viajes', true);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('comprobantes_venta_viajes')) {
            return;
        }

        if ($this->db->table('comprobantes_venta_viajes')->countAllResults() > 0) {
            throw new RuntimeException('Ya hay tramos facturados vinculados: no se revierte la tabla de vínculos.');
        }

        $this->forge->dropTable('comprobantes_venta_viajes', true);
    }

    /** SQLite (pruebas) no admite nombres de foreign key; MySQL los conserva. */
    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
