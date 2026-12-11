<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Encabezado de comprobantes de venta y su estado (especificación §5.14).
 *
 * ARCA asigna el número al autorizar: `numero` queda NULL mientras el
 * comprobante es un borrador. El índice único por
 * (`empresa_id`, `tipo_comprobante`, `punto_venta`, `numero`) se apoya en que
 * MySQL y SQLite consideran distintos los NULL en un índice único: se pueden
 * tener varios borradores sin número, pero nunca dos comprobantes autorizados
 * con el mismo número en la misma empresa, tipo y punto de venta. La
 * idempotencia de la emisión se sostiene con el único
 * (`empresa_id`, `external_reference`), que se genera antes de llamar a ARCA.
 *
 * `cliente_id` referencia el padrón compartido `clientes`. La clave foránea es
 * compuesta (`empresa_id`, `cliente_id`) contra el índice único
 * (`empresa_id`, `id`) que ya expone `clientes`: así la base impide asociar un
 * comprobante con un cliente de otra empresa, igual que los recibos de
 * cobranza. Los datos fiscales del receptor viven en `clientes` (ver
 * `2026-12-11-100000_AddDatosFiscalesReceptorToClientes`).
 */
final class CreateComprobantesVenta extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'cliente_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'tipo_comprobante' => ['type' => 'INT', 'constraint' => 11],
            'punto_venta' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'numero' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'external_reference' => ['type' => 'VARCHAR', 'constraint' => 64],
            'fecha' => ['type' => 'DATE'],
            'concepto' => ['type' => 'INT', 'constraint' => 11],
            'moneda' => ['type' => 'VARCHAR', 'constraint' => 3, 'default' => 'PES'],
            'cotizacion' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 1],
            'imp_total' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'imp_neto' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'imp_iva' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'imp_trib' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'imp_tot_conc' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'imp_op_ex' => ['type' => 'DECIMAL', 'constraint' => '18,2', 'default' => 0],
            'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'BORRADOR'],
            'cae' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'cae_vencimiento' => ['type' => 'DATE', 'null' => true],
            'observaciones' => ['type' => 'TEXT', 'null' => true],
            'anulado' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'anulacion_motivo' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        // Varios borradores con numero NULL; autorizado: único por empresa/tipo/punto.
        $this->forge->addUniqueKey(['empresa_id', 'tipo_comprobante', 'punto_venta', 'numero'], 'uq_comprobantes_venta_numero');
        // Clave de idempotencia de la emisión.
        $this->forge->addUniqueKey(['empresa_id', 'external_reference'], 'uq_comprobantes_venta_referencia');
        $this->forge->addKey(['empresa_id', 'cliente_id', 'fecha'], false, false, 'idx_comprobantes_venta_cliente');
        $this->forge->addKey(['empresa_id', 'estado', 'fecha'], false, false, 'idx_comprobantes_venta_estado');
        $this->forge->addKey(['empresa_id', 'fecha'], false, false, 'idx_comprobantes_venta_periodo');
        $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_comprobantes_venta_empresa'));
        $this->forge->addForeignKey(
            ['empresa_id', 'cliente_id'],
            'clientes',
            ['empresa_id', 'id'],
            'RESTRICT',
            'RESTRICT',
            $this->fk('fk_comprobantes_venta_cliente'),
        );

        $this->forge->createTable('comprobantes_venta', true);
    }

    public function down(): void
    {
        if (! $this->db->tableExists('comprobantes_venta')) {
            return;
        }
        if ($this->db->table('comprobantes_venta')->countAllResults() > 0) {
            throw new RuntimeException('Ya hay comprobantes registrados: no se revierte el esquema de facturación.');
        }

        $this->forge->dropTable('comprobantes_venta', true);
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
