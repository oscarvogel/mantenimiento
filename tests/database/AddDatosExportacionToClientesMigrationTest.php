<?php

declare(strict_types=1);

use App\Database\Migrations\AddDatosExportacionToClientes;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class AddDatosExportacionToClientesMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la migración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->database->query(
            'CREATE TABLE clientes ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre VARCHAR(255) NOT NULL, '
            . 'condicion_iva_receptor_id INT NULL)'
        );
        $this->database->table('clientes')->insert([
            'id' => 1, 'empresa_id' => 4, 'nombre' => 'Cliente existente', 'condicion_iva_receptor_id' => 9,
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-23-100000_AddDatosExportacionToClientes.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAgregaLasColumnasDeExportacionYEsIdempotente(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();

        foreach ([
            'pais_exportacion_codigo', 'pais_exportacion_nombre', 'domicilio_exportacion',
            'cuit_pais_cliente', 'id_impositivo_extranjero',
        ] as $columna) {
            self::assertTrue($this->database->fieldExists($columna, 'clientes'), 'Falta ' . $columna);
        }

        $existente = $this->database->table('clientes')->where('id', 1)->get()->getRowArray();
        self::assertNotNull($existente);
        self::assertNull($existente['pais_exportacion_codigo']);
        self::assertNull($existente['pais_exportacion_nombre']);
        self::assertNull($existente['domicilio_exportacion']);
        self::assertNull($existente['cuit_pais_cliente']);
        self::assertNull($existente['id_impositivo_extranjero']);
    }

    public function testDownEliminaLasColumnasSinTocarElCliente(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        foreach ([
            'pais_exportacion_codigo', 'pais_exportacion_nombre', 'domicilio_exportacion',
            'cuit_pais_cliente', 'id_impositivo_extranjero',
        ] as $columna) {
            self::assertFalse($this->database->fieldExists($columna, 'clientes'), 'Sobró ' . $columna);
        }

        self::assertSame(1, $this->database->table('clientes')->countAllResults());
    }

    public function testUpYDownSinTablaNoFallan(): void
    {
        $this->database->query('DROP TABLE clientes');
        $this->database->resetDataCache();

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        self::assertFalse($this->database->tableExists('clientes'));
    }

    private function migration(): AddDatosExportacionToClientes
    {
        return new AddDatosExportacionToClientes(Database::forge($this->database));
    }
}
