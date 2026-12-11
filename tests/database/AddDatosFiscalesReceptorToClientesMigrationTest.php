<?php

declare(strict_types=1);

use App\Database\Migrations\AddDatosFiscalesReceptorToClientes;
use App\Domain\Customers\CustomerImportRow;
use App\Infrastructure\Customers\CodeIgniterCustomerImportStore;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * La ampliación de `clientes` agrega dos columnas nullables y no toca las
 * columnas existentes: el importador y los lectores actuales siguen andando
 * sin cambios.
 */
final class AddDatosFiscalesReceptorToClientesMigrationTest extends TestCase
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
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        $this->database->query(
            'CREATE TABLE clientes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                empresa_id INTEGER NOT NULL,
                nombre VARCHAR(255) NOT NULL,
                identificacion_fiscal VARCHAR(50) NULL,
                identificacion_fiscal_pais VARCHAR(50) NULL,
                direccion VARCHAR(500) NULL,
                provincia VARCHAR(255) NULL,
                localidad VARCHAR(255) NULL,
                localidad_id INTEGER NULL,
                contacto VARCHAR(255) NULL,
                telefono VARCHAR(50) NULL,
                email VARCHAR(255) NULL,
                activo INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL,
                deleted_at TEXT NULL,
                origen VARCHAR(80) NOT NULL,
                codigo_origen VARCHAR(80) NOT NULL
            )',
        );
        $this->database->query('CREATE UNIQUE INDEX uq_clientes_empresa_id ON clientes (empresa_id, id)');
        $this->database->table('clientes')->insert([
            'empresa_id' => 7,
            'nombre' => 'Cliente existente',
            'identificacion_fiscal' => '20-12345678-3',
            'activo' => 1,
            'origen' => 'test',
            'codigo_origen' => '1',
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100000_AddDatosFiscalesReceptorToClientes.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAgregaColumnasNullablesYConservaLosDatosExistentes(): void
    {
        $migration = new AddDatosFiscalesReceptorToClientes(Database::forge($this->database));
        $migration->up();
        // Idempotente: una segunda ejecución no falla ni duplica columnas.
        $migration->up();

        $columns = [];
        foreach ($this->database->getFieldData('clientes') as $field) {
            $columns[$field->name] = $field;
        }

        foreach (['identificacion_fiscal_tipo', 'condicion_iva_receptor_id'] as $column) {
            self::assertArrayHasKey($column, $columns, 'Falta la columna ' . $column);
            self::assertTrue((bool) $columns[$column]->nullable, $column . ' debe ser nullable');
        }

        $row = $this->database->table('clientes')->where('origen', 'test')->get()->getRowArray();
        self::assertSame('20-12345678-3', $row['identificacion_fiscal']);
        self::assertNull($row['identificacion_fiscal_tipo']);
        self::assertNull($row['condicion_iva_receptor_id']);
    }

    public function testElImportadorDeClientesYLosLectoresSiguenFuncionando(): void
    {
        (new AddDatosFiscalesReceptorToClientes(Database::forge($this->database)))->up();

        $row = CustomerImportRow::validate([
            'origen' => 'gestya',
            'codigo_origen' => '900',
            'nombre' => 'Cliente importado',
            'identificacion_fiscal' => '30-71234567-8',
            'identificacion_fiscal_pais' => 'AR',
            'direccion' => '',
            'provincia' => '',
            'localidad' => '',
            'contacto' => '',
            'telefono' => '',
            'email' => '',
            'activo' => '1',
        ]);
        self::assertSame([], $row['errors']);

        (new CodeIgniterCustomerImportStore($this->database))->insertClient(7, $row['data']);

        $imported = $this->database->table('clientes')->where('origen', 'gestya')->get()->getRowArray();
        self::assertNotNull($imported);
        self::assertSame('30-71234567-8', $imported['identificacion_fiscal']);
        self::assertNull($imported['identificacion_fiscal_tipo']);
        self::assertNull($imported['condicion_iva_receptor_id']);

        // Los lectores actuales piden columnas de siempre y siguen obteniendo filas.
        $rows = $this->database->table('clientes')
            ->select('id, nombre, identificacion_fiscal')
            ->orderBy('id')->get()->getResultArray();
        self::assertCount(2, $rows);
    }

    public function testDownQuitaLasColumnasYSigueSiendoSeguroRepetirlo(): void
    {
        $migration = new AddDatosFiscalesReceptorToClientes(Database::forge($this->database));
        $migration->up();
        $migration->down();
        $migration->down();

        self::assertFalse($this->database->fieldExists('identificacion_fiscal_tipo', 'clientes'));
        self::assertFalse($this->database->fieldExists('condicion_iva_receptor_id', 'clientes'));

        $row = $this->database->table('clientes')->where('origen', 'test')->get()->getRowArray();
        self::assertSame('20-12345678-3', $row['identificacion_fiscal']);

        $migration->up();
        self::assertTrue($this->database->fieldExists('identificacion_fiscal_tipo', 'clientes'));
        self::assertTrue($this->database->fieldExists('condicion_iva_receptor_id', 'clientes'));
    }
}
