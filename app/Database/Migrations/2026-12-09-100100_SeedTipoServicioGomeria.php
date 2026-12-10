<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Alta del tipo de servicio de gomería (especificación §5.12).
 *
 * `tipos_servicio` es un catálogo único por `codigo`: el tipo `GOMERIA` es del
 * sistema y no de una empresa, para que cualquier empresa pueda abrir una orden
 * de gomería sin cargar el servicio a mano. La migración es idempotente: si el
 * código ya existe, no lo duplica ni pisa su nombre.
 */
final class SeedTipoServicioGomeria extends Migration
{
    private const CODE = 'GOMERIA';
    private const NAME = 'Gomería';

    public function up(): void
    {
        if ($this->db->table('tipos_servicio')->where('codigo', self::CODE)->countAllResults() > 0) {
            return;
        }

        $row = [
            'codigo' => self::CODE,
            'nombre' => self::NAME,
            'descripcion' => 'Reparación, recapado y vulcanizado de neumáticos.',
            'activo' => 1,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($this->db->fieldExists('empresa_id', 'tipos_servicio')) {
            $row['empresa_id'] = null;
        }

        $this->db->table('tipos_servicio')->insert($row);
    }

    public function down(): void
    {
        $row = $this->db->table('tipos_servicio')->select('id')->where('codigo', self::CODE)->get()->getRowArray();
        if ($row === null) {
            return;
        }

        $id = (int) $row['id'];
        $references = [
            'ordenes_trabajo' => 'tipo_servicio_id',
            'planes_mantenimiento' => 'tipo_servicio_id',
            'tipo_servicio_tareas' => 'tipo_servicio_id',
            'tipo_servicio_materiales' => 'tipo_servicio_id',
        ];
        foreach ($references as $table => $column) {
            if ($this->db->tableExists($table) && $this->db->table($table)->where($column, $id)->countAllResults() > 0) {
                return;
            }
        }

        $this->db->table('tipos_servicio')->where('id', $id)->delete();
    }
}
