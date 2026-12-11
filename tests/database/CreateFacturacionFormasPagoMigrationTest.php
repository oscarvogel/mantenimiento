<?php

declare(strict_types=1);

use App\Database\Migrations\CreateFacturacionFormasPago;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Catálogo de formas de pago por empresa: estructura, unicidad por descripción
 * y reversión segura.
 */
final class CreateFacturacionFormasPagoMigrationTest extends TestCase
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
        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa de prueba'],
            ['id' => 8, 'razon_social' => 'Otra empresa'],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100200_CreateFacturacionFormasPago.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaElCatalogoConUnicidadPorEmpresaYDescripcion(): void
    {
        $migration = new CreateFacturacionFormasPago(Database::forge($this->database));
        $migration->up();

        self::assertTrue($this->database->tableExists('facturacion_formas_pago'));
        foreach (['id', 'empresa_id', 'descripcion', 'activo', 'created_at', 'updated_at'] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'facturacion_formas_pago'), 'Falta la columna ' . $column);
        }

        $this->database->table('facturacion_formas_pago')->insert([
            'empresa_id' => 7,
            'descripcion' => 'Transferencia bancaria',
        ]);

        try {
            $this->database->table('facturacion_formas_pago')->insert([
                'empresa_id' => 7,
                'descripcion' => 'Transferencia bancaria',
            ]);
            self::fail('La forma de pago no se puede repetir dentro de la empresa.');
        } catch (DatabaseException) {
            self::assertSame(1, $this->database->table('facturacion_formas_pago')->countAllResults());
        }

        $this->database->table('facturacion_formas_pago')->insert([
            'empresa_id' => 8,
            'descripcion' => 'Transferencia bancaria',
        ]);
        self::assertSame(2, $this->database->table('facturacion_formas_pago')->countAllResults());
    }

    public function testDownEliminaLaTablaYSePuedeVolverASubir(): void
    {
        $migration = new CreateFacturacionFormasPago(Database::forge($this->database));
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertFalse($this->database->tableExists('facturacion_formas_pago'));

        $migration->up();
        self::assertTrue($this->database->tableExists('facturacion_formas_pago'));
    }
}
