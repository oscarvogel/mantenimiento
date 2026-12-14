<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Fechas de servicio del comprobante (ARCA, campos 10049).
 *
 * Con concepto 2 (Servicios) o 3 (Productos y servicios) ARCA exige el
 * período facturado y el vencimiento del pago; sin ellos rechaza la emisión.
 * Las tres columnas admiten NULL porque los comprobantes anteriores a esta
 * migración son concepto 1 (productos) o fueron rechazados antes de existir
 * estas fechas.
 */
final class AddFechasServicioToComprobantesVenta extends Migration
{
    private const TABLA = 'comprobantes_venta';

    private const COLUMNAS = [
        'fecha_servicio_desde',
        'fecha_servicio_hasta',
        'fecha_vencimiento_pago',
    ];

    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->tableExists(self::TABLA)) {
            return;
        }

        foreach (self::COLUMNAS as $columna) {
            if ($this->db->fieldExists($columna, self::TABLA)) {
                continue;
            }

            $this->forge->addColumn(self::TABLA, [
                $columna => ['type' => 'DATE', 'null' => true],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->tableExists(self::TABLA)) {
            return;
        }

        foreach (self::COLUMNAS as $columna) {
            if (! $this->db->fieldExists($columna, self::TABLA)) {
                continue;
            }

            $this->dropColumn($columna);
            $this->db->resetDataCache();
        }
    }

    /**
     * En SQLite se usa `ALTER TABLE ... DROP COLUMN` (3.35+): el `Forge`
     * reconstruye la tabla y falla con las claves únicas de esta migración.
     * En MySQL/MariaDB el Forge resuelve índices y claves foráneas.
     */
    private function dropColumn(string $column): void
    {
        if ($this->db->DBDriver === 'SQLite3') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->prefixTable(self::TABLA)
                . ' DROP COLUMN ' . $this->db->escapeIdentifiers($column)
            );

            return;
        }

        $this->forge->dropColumn(self::TABLA, $column);
    }
}
