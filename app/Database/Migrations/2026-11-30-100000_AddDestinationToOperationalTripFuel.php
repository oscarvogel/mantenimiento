<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Destino de cada carga de combustible del viaje.
 *
 * No todos los litros que se cargan en un viaje los consume el tractor: el
 * gasoil de la cámara fría o del equipo de frío se carga en el mismo viaje y
 * suma como costo, pero no como consumo del camión. Sin esta columna, el
 * L/100 km del viaje y el promedio de la flota salían inflados.
 *
 * Las cargas históricas quedan en `TRACTOR` por el valor por defecto: el
 * circuito anterior no distinguía destinos.
 */
final class AddDestinationToOperationalTripFuel extends Migration
{
    private const TABLE = 'viaje_operativo_combustible';
    private const COLUMN = 'destino';

    public function up(): void
    {
        $this->db->resetDataCache();
        if (! in_array(self::COLUMN, $this->db->getFieldNames(self::TABLE), true)) {
            $this->forge->addColumn(self::TABLE, [
                self::COLUMN => [
                    'type' => 'VARCHAR',
                    'constraint' => 20,
                    'default' => 'TRACTOR',
                    'null' => false,
                    'after' => 'litros',
                ],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();
        if (! in_array(self::COLUMN, $this->db->getFieldNames(self::TABLE), true)) {
            return;
        }

        $table = $this->db->protectIdentifiers(self::TABLE, true);
        $camara = (int) $this->db->query(
            'SELECT COUNT(*) AS total FROM ' . $table . " WHERE " . self::COLUMN . " = 'CAMARA_FRIA'",
        )->getRowArray()['total'];
        if ($camara > 0) {
            throw new RuntimeException(
                'down() no puede quitar el destino del combustible mientras haya cargas de cámara fría: se perdería la distinción.',
            );
        }

        $this->forge->dropColumn(self::TABLE, self::COLUMN);
        $this->db->resetDataCache();
    }
}
