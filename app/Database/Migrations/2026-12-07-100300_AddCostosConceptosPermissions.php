<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Permisos del catálogo de conceptos de costo.
 *
 * Los permisos se crean **sin asignar a ningún rol**: la funcionalidad queda apagada
 * hasta que el administrador la habilite a propósito. Mientras nadie tenga
 * `costos_conceptos.ver`, el cierre de órdenes se comporta exactamente como hoy.
 *
 * `costos_conceptos.ver` habilita usar el catálogo en el cierre y exige justificar el
 * cierre sin costos. `costos_conceptos.editar` administra el catálogo y las plantillas
 * por tipo de servicio.
 */
final class AddCostosConceptosPermissions extends Migration
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        'costos_conceptos.ver' => 'Consultar los conceptos de costo y usarlos al cerrar una orden de trabajo',
        'costos_conceptos.editar' => 'Administrar los conceptos de costo y las plantillas por tipo de servicio',
    ];

    public function up(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (self::PERMISSIONS as $key => $description) {
            if ($this->db->table('permisos')->where('clave', $key)->countAllResults() > 0) {
                continue;
            }

            $this->db->table('permisos')->insert([
                'clave' => $key,
                'descripcion' => $description,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $rows = $this->db->table('permisos')->select('id')->whereIn('clave', array_keys(self::PERMISSIONS))->get()->getResultArray();
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        if ($ids === []) {
            return;
        }

        $this->db->table('rol_permisos')->whereIn('permiso_id', $ids)->delete();
        $this->db->table('permisos')->whereIn('id', $ids)->delete();
    }
}
