<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Permisos del contexto Facturación (especificación §5.14 y §6.13).
 *
 * La funcionalidad queda apagada hasta que un administrador la habilite a
 * propósito: esta migración crea los permisos pero **no los asigna a ningún
 * rol**. La asignación es una decisión operativa, no un efecto de despliegue.
 */
final class AddFacturacionPermissions extends Migration
{
    private const PERMISSIONS = [
        'facturacion.ver' => 'Consultar comprobantes de venta y sus catálogos',
        'facturacion.emitir' => 'Emitir y autorizar comprobantes de venta ante ARCA',
        'facturacion.imprimir' => 'Imprimir o descargar comprobantes de venta',
        'facturacion.configurar' => 'Configurar la conexión de facturación de la empresa',
    ];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (self::PERMISSIONS as $key => $description) {
            if (! $this->db->table('permisos')->where('clave', $key)->countAllResults()) {
                $this->db->table('permisos')->insert([
                    'clave' => $key,
                    'descripcion' => $description,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $rows = $this->db->table('permisos')->select('id')->whereIn('clave', array_keys(self::PERMISSIONS))->get()->getResultArray();
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        if ($ids === []) {
            return;
        }

        // Defensivo: si alguien los asignó después, se retiran con el permiso.
        $this->db->table('rol_permisos')->whereIn('permiso_id', $ids)->delete();
        $this->db->table('permisos')->whereIn('id', $ids)->delete();
    }
}
