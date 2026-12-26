<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Rol «Liquidador de choferes»: consulta viajes y liquida al chofer.
 *
 * No crea permisos ni toca los demás roles o usuarios. No incluye
 * `viajes.operar` (editar, anular, cargar costos o cerrar viajes) ni
 * `viajes.economico.ver` (datos de la empresa).
 */
final class AddDriverSettlementClerkRole extends Migration
{
    public const ROLE = 'Liquidador de choferes';

    public const DESCRIPTION = 'Consultar viajes, ver e imprimir la liquidación del chofer y marcar o revertir su pago. No edita ni anula viajes ni ve datos de la empresa.';

    public const PERMISSIONS = ['viajes.ver', 'viajes.liquidacion_chofer.ver', 'viajes.liquidar'];

    public function up(): void
    {
        $rows = $this->db->table('permisos')->select('id, clave')
            ->whereIn('clave', self::PERMISSIONS)->get()->getResultArray();
        $permissionIds = array_column($rows, 'id', 'clave');
        $missing = array_diff(self::PERMISSIONS, array_keys($permissionIds));
        if ($missing !== []) {
            throw new RuntimeException('No se creó el rol «' . self::ROLE . '»: faltan los permisos ' . implode(', ', $missing) . '.');
        }

        $now = date('Y-m-d H:i:s');
        if ($this->roleId() === null) {
            $this->db->table('roles')->insert([
                'nombre' => self::ROLE,
                'descripcion' => self::DESCRIPTION,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = $this->roleId();
        foreach ($permissionIds as $permissionId) {
            $relation = ['rol_id' => $roleId, 'permiso_id' => (int) $permissionId];
            if (! $this->db->table('rol_permisos')->where($relation)->countAllResults()) {
                $this->db->table('rol_permisos')->insert($relation + ['created_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        $roleId = $this->roleId();
        // Si ya se asignó a alguien se conserva: borrarlo lo dejaría sin acceso.
        if ($roleId === null || $this->db->table('usuario_roles')->where('rol_id', $roleId)->countAllResults() > 0) {
            return;
        }

        $this->db->table('rol_permisos')->where('rol_id', $roleId)->delete();
        $this->db->table('roles')->where('id', $roleId)->delete();
    }

    private function roleId(): ?int
    {
        $row = $this->db->table('roles')->select('id')->where('nombre', self::ROLE)->get()->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }
}
