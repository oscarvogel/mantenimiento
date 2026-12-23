<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Datos de exportación de la Factura E (tipo 19 de ARCA) en el encabezado y
 * los renglones del comprobante de venta.
 *
 * Todas las columnas son nullable: los comprobantes A/B/C existentes no se
 * modifican y no necesitan datos de exportación. El dominio exige los
 * campos de operación solo cuando el comprobante es tipo 19.
 */
final class AddExportacionToComprobantesVenta extends Migration
{
    private const HEADER_TABLE = 'comprobantes_venta';

    private const DETAIL_TABLE = 'comprobantes_venta_detalle';

    private const HEADER_COLUMNS = [
        'tipo_expo' => [
            'type' => 'TINYINT',
            'constraint' => 1,
            'null' => true,
            'after' => 'fecha_vencimiento_pago',
        ],
        'dst_cmp' => [
            'type' => 'INT',
            'constraint' => 11,
            'null' => true,
            'after' => 'tipo_expo',
        ],
        'dst_cmp_nombre' => [
            'type' => 'VARCHAR',
            'constraint' => 100,
            'null' => true,
            'after' => 'dst_cmp',
        ],
        'domicilio_cliente' => [
            'type' => 'VARCHAR',
            'constraint' => 300,
            'null' => true,
            'after' => 'dst_cmp_nombre',
        ],
        'cuit_pais_cliente' => [
            'type' => 'VARCHAR',
            'constraint' => 11,
            'null' => true,
            'after' => 'domicilio_cliente',
        ],
        'id_impositivo' => [
            'type' => 'VARCHAR',
            'constraint' => 50,
            'null' => true,
            'after' => 'cuit_pais_cliente',
        ],
        'forma_pago' => [
            'type' => 'VARCHAR',
            'constraint' => 50,
            'null' => true,
            'after' => 'id_impositivo',
        ],
        'incoterms' => [
            'type' => 'VARCHAR',
            'constraint' => 3,
            'null' => true,
            'after' => 'forma_pago',
        ],
        'incoterms_ds' => [
            'type' => 'VARCHAR',
            'constraint' => 20,
            'null' => true,
            'after' => 'incoterms',
        ],
        'idioma_cbte' => [
            'type' => 'TINYINT',
            'constraint' => 1,
            'null' => true,
            'after' => 'incoterms_ds',
        ],
        'fecha_pago' => [
            'type' => 'DATE',
            'null' => true,
            'after' => 'idioma_cbte',
        ],
        'permiso_existente' => [
            'type' => 'VARCHAR',
            'constraint' => 1,
            'null' => true,
            'after' => 'fecha_pago',
        ],
    ];

    private const DETAIL_COLUMNS = [
        'umed' => [
            'type' => 'INT',
            'constraint' => 11,
            'null' => true,
            'after' => 'equipo_id',
        ],
        'codigo_exportacion' => [
            'type' => 'VARCHAR',
            'constraint' => 50,
            'null' => true,
            'after' => 'umed',
        ],
        'bonificacion' => [
            'type' => 'DECIMAL',
            'constraint' => '18,2',
            'null' => true,
            'after' => 'codigo_exportacion',
        ],
    ];

    public function up(): void
    {
        $this->agregarColumnas(self::HEADER_TABLE, self::HEADER_COLUMNS);
        $this->agregarColumnas(self::DETAIL_TABLE, self::DETAIL_COLUMNS);
    }

    public function down(): void
    {
        $this->quitarColumnas(self::DETAIL_TABLE, self::DETAIL_COLUMNS);
        $this->quitarColumnas(self::HEADER_TABLE, self::HEADER_COLUMNS);
    }

    /** @param array<string,array<string,mixed>> $columns */
    private function agregarColumnas(string $table, array $columns): void
    {
        if (! $this->db->tableExists($table)) {
            return;
        }
        $this->db->resetDataCache();

        foreach ($columns as $column => $definition) {
            if ($this->db->fieldExists($column, $table)) {
                continue;
            }
            $this->forge->addColumn($table, [$column => $definition]);
            $this->db->resetDataCache();
        }
    }

    /** @param array<string,array<string,mixed>> $columns */
    private function quitarColumnas(string $table, array $columns): void
    {
        if (! $this->db->tableExists($table)) {
            return;
        }
        $this->db->resetDataCache();

        foreach (array_reverse(array_keys($columns)) as $column) {
            if (! $this->db->fieldExists($column, $table)) {
                continue;
            }
            $this->forge->dropColumn($table, $column);
            $this->db->resetDataCache();
        }
    }
}
