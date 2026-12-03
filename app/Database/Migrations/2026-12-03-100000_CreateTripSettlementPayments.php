<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Pago de la liquidación del chofer por viaje.
 *
 * No es un estado del viaje: el viaje sigue Finalizado y el pago es un hecho
 * posterior sobre la liquidación. Se guarda el desglose congelado con el que
 * se pagó (comisión, otros haberes, gastos a favor del chofer, anticipos de
 * sueldo y saldo de caja) para que el comprobante no dependa de un recálculo.
 *
 * Una liquidación activa por viaje y chofer. La reversión es lógica: se anula
 * con motivo y se conserva el registro.
 *
 * Permiso nuevo `viajes.liquidar` para marcar y revertir el pago. Se otorga a
 * los roles que ya operan viajes (y al Administrador); Gerencial conserva solo
 * la consulta del permiso existente `viajes.liquidacion_chofer.ver`.
 */
final class CreateTripSettlementPayments extends Migration
{
    private const TABLE = 'viaje_operativo_liquidaciones';

    private const PERMISSION = 'viajes.liquidar';

    private const GRANTED_WHEN_ROLE_HAS = ['viajes.operar'];

    public function up(): void
    {
        if (! $this->db->tableExists(self::TABLE)) {
            $this->forge->addField([
                'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'sucursal_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'viaje_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'empleado_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'fecha_pago' => ['type' => 'DATETIME'],
                'comision_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'otros_haberes_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'gastos_chofer_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'anticipos_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'caja_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'total_ars' => ['type' => 'DECIMAL', 'constraint' => '18,4', 'default' => 0],
                'medio_pago_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'comprobante' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
                'observaciones' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
                'pagado_por' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'created_at' => ['type' => 'DATETIME', 'null' => true],
                'updated_at' => ['type' => 'DATETIME', 'null' => true],
                'anulado_at' => ['type' => 'DATETIME', 'null' => true],
                'anulado_por' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
                'motivo_anulacion' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            ]);
            $this->forge->addKey('id', true);
            $this->forge->addKey(['empresa_id', 'viaje_id', 'anulado_at'], false, false, 'idx_viaje_op_liq_viaje');
            $this->forge->addKey(['empresa_id', 'empleado_id', 'fecha_pago'], false, false, 'idx_viaje_op_liq_empleado');
            $this->forge->addForeignKey('empresa_id', 'empresas', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_viaje_op_liq_empresa'));
            $this->forge->addForeignKey('viaje_id', 'viajes_operativos', 'id', 'CASCADE', 'RESTRICT', $this->fk('fk_viaje_op_liq_viaje'));
            $this->forge->addForeignKey('empleado_id', 'empleados', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_viaje_op_liq_empleado'));
            $this->forge->addForeignKey('medio_pago_id', 'viajes_medios_pago', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_viaje_op_liq_medio'));
            $this->forge->addForeignKey('pagado_por', 'usuarios', 'id', 'RESTRICT', 'RESTRICT', $this->fk('fk_viaje_op_liq_pagado_por'));
            $this->forge->addForeignKey('anulado_por', 'usuarios', 'id', 'SET NULL', 'RESTRICT', $this->fk('fk_viaje_op_liq_anulado_por'));
            $this->forge->createTable(self::TABLE, true);
        }

        $this->grantPermission();
    }

    public function down(): void
    {
        if ($this->db->tableExists(self::TABLE) && $this->db->table(self::TABLE)->countAllResults() > 0) {
            throw new \RuntimeException('Ya hay pagos de liquidación registrados: no se revierte el circuito.');
        }

        $this->forge->dropTable(self::TABLE, true);

        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db->table('permisos')->select('id')->where('clave', self::PERMISSION)->get()->getResultArray(),
        );
        if ($ids !== []) {
            $this->db->table('rol_permisos')->whereIn('permiso_id', $ids)->delete();
            $this->db->table('permisos')->whereIn('id', $ids)->delete();
        }
    }

    private function fk(string $name): string
    {
        return $this->db->DBDriver === 'SQLite3' ? '' : $name;
    }

    private function grantPermission(): void
    {
        $now = date('Y-m-d H:i:s');
        if (! $this->db->table('permisos')->where('clave', self::PERMISSION)->countAllResults()) {
            $this->db->table('permisos')->insert([
                'clave' => self::PERMISSION,
                'descripcion' => 'Marcar y revertir el pago de la liquidación del chofer de un viaje',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $permission = $this->db->table('permisos')->select('id')->where('clave', self::PERMISSION)->get()->getRowArray();
        $permissionId = (int) ($permission['id'] ?? 0);
        if ($permissionId === 0) {
            return;
        }

        $roleIds = [];
        foreach ($this->db->table('roles')->select('id')->where('nombre', 'Administrador')->get()->getResultArray() as $role) {
            $roleIds[(int) $role['id']] = true;
        }

        $sourceIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->db->table('permisos')->select('id')->whereIn('clave', self::GRANTED_WHEN_ROLE_HAS)->get()->getResultArray(),
        );
        if ($sourceIds !== []) {
            foreach ($this->db->table('rol_permisos')->select('rol_id')->whereIn('permiso_id', $sourceIds)->get()->getResultArray() as $row) {
                $roleIds[(int) $row['rol_id']] = true;
            }
        }

        foreach (array_keys($roleIds) as $roleId) {
            $relation = ['rol_id' => $roleId, 'permiso_id' => $permissionId];
            if (! $this->db->table('rol_permisos')->where($relation)->countAllResults()) {
                $this->db->table('rol_permisos')->insert($relation + ['created_at' => $now]);
            }
        }
    }
}
