<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Datos fiscales del receptor sobre el padrón compartido de clientes
 * (especificación §5.14; plan de facturación §3, decisión del 11/12/2026).
 *
 * Facturación no crea una tabla propia de clientes: el número de documento ya
 * vive en `clientes.identificacion_fiscal` y lo usan Viajes, la cuenta
 * corriente y el PDF de recibos. Duplicarlo dejaría el mismo dato en dos
 * lugares. Esta migración es una ampliación coordinada con el contexto de
 * clientes y queda registrada en `docs/CONTRATOS_ENTRE_CONTEXTOS.md` §8.
 *
 * - `identificacion_fiscal_tipo`: código de documento de ARCA (80 = CUIT,
 *   96 = DNI, 99 = otro).
 * - `condicion_iva_receptor_id`: condición de IVA del receptor (1, 4, 5, 6,
 *   7, 8, 9, 10, 11 y 13 en los códigos de ARCA).
 *
 * Ambas columnas son NULL a propósito: el importador de clientes y todos los
 * lectores actuales siguen funcionando sin cambios, y un cliente sin datos
 * fiscales todavía no puede ser receptor. La normalización del número a
 * dígitos es una regla del caso de uso de emisión (H2), no de la migración.
 */
final class AddDatosFiscalesReceptorToClientes extends Migration
{
    private const TABLE = 'clientes';

    private const COLUMNS = [
        'identificacion_fiscal_tipo' => [
            'type' => 'INT',
            'constraint' => 11,
            'null' => true,
            'after' => 'identificacion_fiscal_pais',
        ],
        'condicion_iva_receptor_id' => [
            'type' => 'INT',
            'constraint' => 11,
            'null' => true,
            'after' => 'identificacion_fiscal_tipo',
        ],
    ];

    public function up(): void
    {
        if (! $this->db->tableExists(self::TABLE)) {
            return;
        }
        $this->db->resetDataCache();

        foreach (self::COLUMNS as $column => $definition) {
            if ($this->db->fieldExists($column, self::TABLE)) {
                continue;
            }
            $this->forge->addColumn(self::TABLE, [$column => $definition]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        if (! $this->db->tableExists(self::TABLE)) {
            return;
        }
        $this->db->resetDataCache();

        foreach (array_reverse(array_keys(self::COLUMNS)) as $column) {
            if (! $this->db->fieldExists($column, self::TABLE)) {
                continue;
            }
            $this->forge->dropColumn(self::TABLE, $column);
            $this->db->resetDataCache();
        }
    }
}
