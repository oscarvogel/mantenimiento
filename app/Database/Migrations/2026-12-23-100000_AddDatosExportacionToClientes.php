<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Datos de exportación del cliente sobre el padrón compartido `clientes`
 * (Factura E, tipo 19 de ARCA).
 *
 * Son columnas nullable: un cliente local o un cliente del exterior con
 * datos incompletos sigue funcionando como hasta ahora. La emisión de una
 * Factura E valida que el país destino, el domicilio y al menos un
 * identificador impositivo estén cargados antes de llamar al portal.
 */
final class AddDatosExportacionToClientes extends Migration
{
    private const TABLE = 'clientes';

    private const COLUMNS = [
        'pais_exportacion_codigo' => [
            'type' => 'VARCHAR',
            'constraint' => 10,
            'null' => true,
            'after' => 'condicion_iva_receptor_id',
        ],
        'pais_exportacion_nombre' => [
            'type' => 'VARCHAR',
            'constraint' => 100,
            'null' => true,
            'after' => 'pais_exportacion_codigo',
        ],
        'domicilio_exportacion' => [
            'type' => 'VARCHAR',
            'constraint' => 300,
            'null' => true,
            'after' => 'pais_exportacion_nombre',
        ],
        'cuit_pais_cliente' => [
            'type' => 'VARCHAR',
            'constraint' => 11,
            'null' => true,
            'after' => 'domicilio_exportacion',
        ],
        'id_impositivo_extranjero' => [
            'type' => 'VARCHAR',
            'constraint' => 50,
            'null' => true,
            'after' => 'cuit_pais_cliente',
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
