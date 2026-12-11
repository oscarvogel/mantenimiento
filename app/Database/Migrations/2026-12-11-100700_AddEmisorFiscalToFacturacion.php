<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Datos fiscales del emisor para la facturación electrónica (H3b).
 *
 * `empresas` solo guarda razón social, nombre de fantasía y CUIT. El domicilio
 * fiscal, la condición de IVA, los ingresos brutos y el inicio de actividades
 * son datos del emisor fiscal y viven en Facturación, no en el maestro de
 * empresas.
 *
 * El comprobante congela el emisor al emitirse (`emisor_*` en
 * `comprobantes_venta`): una reimpresión posterior no puede mostrar un domicilio
 * o una condición de IVA que no eran los del momento de autorizar. El CUIT del
 * certificado se guarda aparte del CUIT legal porque el QR fiscal usa el del
 * certificado del portal y el encabezado usa el legal.
 *
 * `facturacion_conexiones.cuit_emisor` es el CUIT que el portal usa para firmar
 * (el del certificado). `comprobantes_venta_detalle.alicuota_porcentaje` congela
 * el porcentaje del renglón: si el catálogo de alícuotas cambia, el comprobante
 * emitido conserva el suyo.
 */
final class AddEmisorFiscalToFacturacion extends Migration
{
    private const EMISORES = 'facturacion_emisores';

    private const SNAPSHOT_COLUMNS = [
        'emisor_cuit' => [
            'type' => 'VARCHAR',
            'constraint' => 11,
            'null' => true,
            'after' => 'observaciones',
        ],
        'emisor_razon_social' => [
            'type' => 'VARCHAR',
            'constraint' => 180,
            'null' => true,
            'after' => 'emisor_cuit',
        ],
        'emisor_domicilio' => [
            'type' => 'VARCHAR',
            'constraint' => 240,
            'null' => true,
            'after' => 'emisor_razon_social',
        ],
        'emisor_condicion_iva_id' => [
            'type' => 'INT',
            'constraint' => 11,
            'null' => true,
            'after' => 'emisor_domicilio',
        ],
        'emisor_ingresos_brutos' => [
            'type' => 'VARCHAR',
            'constraint' => 40,
            'null' => true,
            'after' => 'emisor_condicion_iva_id',
        ],
        'emisor_inicio_actividades' => [
            'type' => 'DATE',
            'null' => true,
            'after' => 'emisor_ingresos_brutos',
        ],
        'emisor_cuit_certificado' => [
            'type' => 'VARCHAR',
            'constraint' => 11,
            'null' => true,
            'after' => 'emisor_inicio_actividades',
        ],
    ];

    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->tableExists(self::EMISORES)) {
            $this->crearEmisores();
        }

        if ($this->db->tableExists('facturacion_conexiones')
            && ! $this->db->fieldExists('cuit_emisor', 'facturacion_conexiones')) {
            $this->forge->addColumn('facturacion_conexiones', [
                'cuit_emisor' => [
                    'type' => 'VARCHAR',
                    'constraint' => 11,
                    'null' => true,
                    'after' => 'ambiente',
                ],
            ]);
            $this->db->resetDataCache();
        }

        if ($this->db->tableExists('comprobantes_venta')) {
            foreach (self::SNAPSHOT_COLUMNS as $column => $definition) {
                if ($this->db->fieldExists($column, 'comprobantes_venta')) {
                    continue;
                }
                $this->forge->addColumn('comprobantes_venta', [$column => $definition]);
                $this->db->resetDataCache();
            }
        }

        if ($this->db->tableExists('comprobantes_venta_detalle')
            && ! $this->db->fieldExists('alicuota_porcentaje', 'comprobantes_venta_detalle')) {
            $this->forge->addColumn('comprobantes_venta_detalle', [
                'alicuota_porcentaje' => [
                    'type' => 'DECIMAL',
                    'constraint' => '6,3',
                    'null' => true,
                    'after' => 'alicuota_iva_id',
                ],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();

        // Si ya se emitió un comprobante, su snapshot es la única constancia
        // fiscal del emisor que tenía en ese momento: no se pierde.
        if ($this->db->tableExists('comprobantes_venta')
            && $this->db->table('comprobantes_venta')->countAllResults() > 0) {
            throw new RuntimeException(
                'Ya hay comprobantes emitidos: no se revierte el snapshot fiscal del emisor.'
            );
        }

        if ($this->db->tableExists('comprobantes_venta')) {
            foreach (array_reverse(array_keys(self::SNAPSHOT_COLUMNS)) as $column) {
                if (! $this->db->fieldExists($column, 'comprobantes_venta')) {
                    continue;
                }
                $this->dropColumn('comprobantes_venta', $column);
                $this->db->resetDataCache();
            }
        }

        if ($this->db->tableExists('comprobantes_venta_detalle')
            && $this->db->fieldExists('alicuota_porcentaje', 'comprobantes_venta_detalle')) {
            $this->dropColumn('comprobantes_venta_detalle', 'alicuota_porcentaje');
            $this->db->resetDataCache();
        }

        if ($this->db->tableExists('facturacion_conexiones')
            && $this->db->fieldExists('cuit_emisor', 'facturacion_conexiones')) {
            $this->dropColumn('facturacion_conexiones', 'cuit_emisor');
            $this->db->resetDataCache();
        }

        if ($this->db->tableExists(self::EMISORES)) {
            $this->forge->dropTable(self::EMISORES, true);
        }
    }

    private function crearEmisores(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'cuit' => ['type' => 'VARCHAR', 'constraint' => 11],
            'razon_social' => ['type' => 'VARCHAR', 'constraint' => 180],
            'nombre_fantasia' => ['type' => 'VARCHAR', 'constraint' => 180, 'null' => true],
            'domicilio' => ['type' => 'VARCHAR', 'constraint' => 240],
            'localidad' => ['type' => 'VARCHAR', 'constraint' => 120],
            'provincia' => ['type' => 'VARCHAR', 'constraint' => 120],
            'codigo_postal' => ['type' => 'VARCHAR', 'constraint' => 20],
            'condicion_iva_id' => ['type' => 'INT', 'constraint' => 11, 'default' => 1],
            'ingresos_brutos' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'inicio_actividades' => ['type' => 'DATE', 'null' => true],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('empresa_id', 'uq_facturacion_emisores_empresa');
        $this->forge->addForeignKey(
            'empresa_id',
            'empresas',
            'id',
            'RESTRICT',
            'RESTRICT',
            $this->fk('fk_facturacion_emisores_empresa'),
        );

        $this->forge->createTable(self::EMISORES, true);
    }

    /** SQLite no acepta nombres de foreign key; MySQL sí. */
    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }

    /**
     * En SQLite se usa `ALTER TABLE ... DROP COLUMN` (3.35+). El `Forge` de
     * CodeIgniter reconstruye la tabla completa y falla con tablas que tienen
     * claves únicas inline, como las de estas migraciones. En MySQL/MariaDB se
     * mantiene el Forge, que resuelve índices y claves foráneas.
     */
    private function dropColumn(string $table, string $column): void
    {
        if ($this->db->DBDriver === 'SQLite3') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->prefixTable($table)
                . ' DROP COLUMN ' . $this->db->escapeIdentifiers($column)
            );

            return;
        }

        $this->forge->dropColumn($table, $column);
    }
}
