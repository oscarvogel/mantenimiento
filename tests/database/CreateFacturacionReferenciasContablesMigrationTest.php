<?php

declare(strict_types=1);

use App\Database\Migrations\CreateFacturacionReferenciasContables;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Catálogo de alícuotas de IVA por empresa: estructura, unicidad por
 * (`empresa_id`, `codigo_arca`) y reversión segura.
 */
final class CreateFacturacionReferenciasContablesMigrationTest extends TestCase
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

        require_once APPPATH . 'Database/Migrations/2026-12-11-100100_CreateFacturacionReferenciasContables.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaElCatalogoConUnicidadPorEmpresaYCodigo(): void
    {
        $migration = new CreateFacturacionReferenciasContables(Database::forge($this->database));
        $migration->up();

        self::assertTrue($this->database->tableExists('facturacion_referencias_contables'));
        foreach (['id', 'empresa_id', 'codigo_arca', 'nombre', 'porcentaje', 'activo', 'created_at', 'updated_at'] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'facturacion_referencias_contables'), 'Falta la columna ' . $column);
        }

        $this->database->table('facturacion_referencias_contables')->insert([
            'empresa_id' => 7,
            'codigo_arca' => 5,
            'nombre' => 'IVA 21 %',
            'porcentaje' => '21.000',
        ]);

        try {
            $this->database->table('facturacion_referencias_contables')->insert([
                'empresa_id' => 7,
                'codigo_arca' => 5,
                'nombre' => 'Repetida',
                'porcentaje' => '21.000',
            ]);
            self::fail('El codigo de ARCA no se puede repetir dentro de la empresa.');
        } catch (DatabaseException) {
            self::assertSame(1, $this->database->table('facturacion_referencias_contables')->countAllResults());
        }

        // El mismo código sí puede existir en otra empresa.
        $this->database->table('facturacion_referencias_contables')->insert([
            'empresa_id' => 8,
            'codigo_arca' => 5,
            'nombre' => 'IVA 21 %',
            'porcentaje' => '21.000',
        ]);
        self::assertSame(2, $this->database->table('facturacion_referencias_contables')->countAllResults());
    }

    public function testDownEliminaLaTablaYSePuedeVolverASubir(): void
    {
        $migration = new CreateFacturacionReferenciasContables(Database::forge($this->database));
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertFalse($this->database->tableExists('facturacion_referencias_contables'));

        $migration->up();
        self::assertTrue($this->database->tableExists('facturacion_referencias_contables'));
    }
}
