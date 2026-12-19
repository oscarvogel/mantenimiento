<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Datos de la propuesta que el chofer envía desde la página pública: fecha de
 * emisión y número del documento propuesto, más la extracción de la IA
 * (datos leídos, confianzas y advertencias) acotada en JSON/TEXT, sin token
 * ni secretos. Todo nullable: las regularizaciones anteriores no los tienen.
 */
final class AddExpirationProposalToRegularizations extends Migration
{
    private const TABLA = 'vencimiento_regularizaciones';

    private const COLUMNAS = [
        'fecha_emision',
        'numero_documento',
        'datos_extraccion',
    ];

    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->tableExists(self::TABLA)) {
            return;
        }

        $definiciones = [
            'fecha_emision' => ['type' => 'DATE', 'null' => true],
            'numero_documento' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'datos_extraccion' => ['type' => 'TEXT', 'null' => true],
        ];

        foreach (self::COLUMNAS as $columna) {
            if ($this->db->fieldExists($columna, self::TABLA)) {
                continue;
            }

            $this->forge->addColumn(self::TABLA, [
                $columna => $definiciones[$columna],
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
