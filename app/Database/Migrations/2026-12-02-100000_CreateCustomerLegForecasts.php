<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Deuda comercial prevista por tramo (#589).
 *
 * - `cliente_cc_previstos`: lo que el cliente va a deber por un tramo según lo
 *   cargado en el viaje, en su moneda original y con la cotización estimada.
 *   **No es deuda exigible ni entra al libro** (`cliente_cc_movimientos`): se
 *   muestra aparte del saldo y no se le imputan cobros. Cada cambio de
 *   cliente, moneda, importe o cotización cierra la versión vigente
 *   (`REEMPLAZADO`) e inserta otra que la referencia, así queda la historia
 *   con sus valores anterior y nuevo. `clave_vigente` hace cumplir "un previsto
 *   vigente por tramo" también ante dos guardados simultáneos. Al formalizarse
 *   el tramo pasa a `FORMALIZADO` y guarda el cargo definitivo que lo
 *   reemplaza.
 * - `cliente_cc_previstos_excepciones`: viajes que, con motivo, no prevén
 *   deuda. Una excepción vigente por viaje; levantarla deja el historial.
 *
 * Es aditiva: no toca viajes, tramos, cargos ni el libro, y **no genera
 * previstos de viajes ya cargados**. Un tramo existente recién prevé deuda
 * cuando se edita después del despliegue.
 */
final class CreateCustomerLegForecasts extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('cliente_cc_previstos')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'cliente_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'sucursal_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'viaje_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'tramo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'moneda' => ['type' => 'CHAR', 'constraint' => 3],
                'importe_original' => ['type' => 'DECIMAL', 'constraint' => '18,4'],
                'cotizacion' => ['type' => 'DECIMAL', 'constraint' => '18,6', 'null' => true],
                'importe_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'null' => true],
                'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'VIGENTE'],
                'clave_vigente' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
                'reemplaza_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'cargo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'motivo_cierre' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
                'cerrado_at' => ['type' => 'DATETIME', 'null' => true],
                'cerrado_por' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['empresa_id', 'id'], 'uq_cliente_cc_previstos_empresa_id');
            $this->forge->addUniqueKey(['empresa_id', 'clave_vigente'], 'uq_cliente_cc_previstos_vigente');
            $this->forge->addKey(['empresa_id', 'cliente_id', 'estado'], false, false, 'idx_cliente_cc_previstos_cliente');
            $this->forge->addKey(['empresa_id', 'tramo_id'], false, false, 'idx_cliente_cc_previstos_tramo');
            $this->forge->addKey(['empresa_id', 'viaje_id'], false, false, 'idx_cliente_cc_previstos_viaje');
            $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_empresa'));
            $this->forge->addForeignKey(['empresa_id', 'cliente_id'], 'clientes', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_cliente'));
            $this->forge->addForeignKey(['empresa_id', 'tramo_id'], 'viaje_operativo_tramos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_tramo'));
            $this->forge->addForeignKey(['empresa_id', 'cargo_id'], 'cliente_cc_cargos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_cargo'));
            $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_autor'));
            $this->forge->addForeignKey('cerrado_por', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_cerro'));
            $this->forge->createTable('cliente_cc_previstos', true);
        }

        if (! $this->db->tableExists('cliente_cc_previstos_excepciones')) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'sucursal_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'viaje_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'motivo' => ['type' => 'VARCHAR', 'constraint' => 500],
                'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'VIGENTE'],
                'clave_vigente' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
                'motivo_levantamiento' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'levantado_at' => ['type' => 'DATETIME', 'null' => true],
                'levantado_por' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addUniqueKey(['empresa_id', 'clave_vigente'], 'uq_cliente_cc_previstos_exc_vigente');
            $this->forge->addKey(['empresa_id', 'viaje_id'], false, false, 'idx_cliente_cc_previstos_exc_viaje');
            $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_exc_empresa'));
            $this->forge->addForeignKey(['empresa_id', 'viaje_id'], 'viajes_operativos', ['empresa_id', 'id'], 'RESTRICT', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_exc_viaje'));
            $this->forge->addForeignKey('created_by', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_exc_autor'));
            $this->forge->addForeignKey('levantado_por', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_cliente_cc_previstos_exc_levanto'));
            $this->forge->createTable('cliente_cc_previstos_excepciones', true);
        }
    }

    public function down(): void
    {
        // Solo se deshace si todavía no hay datos: la historia del previsto no se borra.
        foreach (['cliente_cc_previstos', 'cliente_cc_previstos_excepciones'] as $table) {
            if ($this->db->tableExists($table) && $this->db->table($table)->countAllResults() > 0) {
                throw new \RuntimeException('La tabla ' . $table . ' ya tiene datos: no se revierte la deuda prevista.');
            }
        }

        $this->forge->dropTable('cliente_cc_previstos_excepciones', true);
        $this->forge->dropTable('cliente_cc_previstos', true);
    }

    /** SQLite (pruebas) no admite nombres de foreign key; MySQL los conserva. */
    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }
}
