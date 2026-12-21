<?php

declare(strict_types=1);

use App\Database\Migrations\CreateNeumaticoArmadoEjes;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Migración `neumatico_armado_ejes`: tabla nueva con único por
 * (empresa_id, equipo_id, eje) y `down()` que la elimina.
 */
final class CreateNeumaticoArmadoEjesMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la migración requiere sqlite3.');
        }
        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true, 'foreignKeys' => true,
        ], false);
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY)');
        $this->database->table('equipos')->insert(['id' => 10, 'empresa_id' => 7]);
        $this->database->table('usuarios')->insert(['id' => 12]);
        require_once APPPATH . 'Database/Migrations/2026-12-21-100000_CreateNeumaticoArmadoEjes.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreatesTheTableWithItsColumnsAndDownDropsIt(): void
    {
        $migration = $this->migration();
        $migration->up();

        self::assertTrue($this->database->tableExists('neumatico_armado_ejes'));
        foreach (['id', 'empresa_id', 'equipo_id', 'eje', 'tipo', 'created_at', 'created_by', 'updated_at', 'updated_by'] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'neumatico_armado_ejes'), 'Falta la columna ' . $column);
        }

        $this->database->table('neumatico_armado_ejes')->insert([
            'empresa_id' => 7,
            'equipo_id' => 10,
            'eje' => 1,
            'tipo' => 'SIMPLE',
            'created_at' => '2026-12-21 10:00:00',
            'created_by' => 12,
            'updated_at' => '2026-12-21 10:00:00',
            'updated_by' => 12,
        ]);
        self::assertSame(1, $this->database->table('neumatico_armado_ejes')->countAllResults());

        $this->expectException(Throwable::class);
        try {
            $this->database->table('neumatico_armado_ejes')->insert([
                'empresa_id' => 7,
                'equipo_id' => 10,
                'eje' => 1,
                'tipo' => 'DOBLE',
            ]);
        } finally {
            $migration->down();
            self::assertFalse($this->database->tableExists('neumatico_armado_ejes'));
        }
    }

    private function migration(): CreateNeumaticoArmadoEjes
    {
        return new CreateNeumaticoArmadoEjes(Database::forge($this->database));
    }
}
