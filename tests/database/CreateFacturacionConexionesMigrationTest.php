<?php

declare(strict_types=1);

use App\Database\Migrations\CreateFacturacionConexiones;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * La migracion crea `facturacion_conexiones` con unicidad por empresa y su
 * `down()` la revierte. Se ejecuta contra SQLite en memoria con la tabla
 * `empresas` previa, igual que el resto de las pruebas de migracion.
 */
final class CreateFacturacionConexionesMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la migracion requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        $this->database->table('empresas')->insert(['id' => 7, 'razon_social' => 'Empresa de prueba']);

        require_once APPPATH . 'Database/Migrations/2026-12-10-100000_CreateFacturacionConexiones.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaLaTablaConSusColumnasYUnicidadPorEmpresa(): void
    {
        $migration = new CreateFacturacionConexiones(Database::forge($this->database));
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('facturacion_conexiones'));

        foreach (['id', 'empresa_id', 'base_url', 'ambiente', 'api_key_cifrada', 'timeout_segundos', 'activo', 'created_at', 'updated_at'] as $column) {
            self::assertTrue(
                $this->database->fieldExists($column, 'facturacion_conexiones'),
                'Falta la columna ' . $column,
            );
        }

        $this->database->table('facturacion_conexiones')->insert([
            'empresa_id' => 7,
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'homologacion',
            'api_key_cifrada' => 'cifrada-de-prueba',
        ]);

        try {
            $this->database->table('facturacion_conexiones')->insert([
                'empresa_id' => 7,
                'base_url' => 'https://otra.example.test',
                'ambiente' => 'produccion',
                'api_key_cifrada' => 'otra-cifrada',
            ]);
            self::fail('Una empresa no puede tener dos conexiones de facturacion.');
        } catch (DatabaseException) {
            self::assertSame(1, $this->database->table('facturacion_conexiones')->countAllResults());
        }
    }

    public function testDownEliminaLaTabla(): void
    {
        $migration = new CreateFacturacionConexiones(Database::forge($this->database));
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertFalse($this->database->tableExists('facturacion_conexiones'));
    }
}
