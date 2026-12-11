<?php

declare(strict_types=1);

use App\Database\Migrations\AddEmisorFiscalToFacturacion;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * La migración de H3b agrega la tabla del emisor, su CUIT de certificado en la
 * conexión, el snapshot fiscal en el comprobante y la alícuota congelada del
 * renglón. `down()` no puede borrar el snapshot si ya hay comprobantes.
 */
final class AddEmisorFiscalToFacturacionMigrationTest extends TestCase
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
        $this->database->table('empresas')->insertBatch([
            ['id' => 4, 'razon_social' => 'TSA'],
            ['id' => 5, 'razon_social' => 'Otra'],
        ]);
        $this->database->query(
            'CREATE TABLE facturacion_conexiones ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL UNIQUE, base_url TEXT NOT NULL, '
            . 'ambiente TEXT NOT NULL, api_key_cifrada TEXT NOT NULL, timeout_segundos INTEGER DEFAULT 60, '
            . 'activo INTEGER DEFAULT 1, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        $this->database->query('CREATE TABLE comprobantes_venta (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE comprobantes_venta_detalle (id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL)');

        require_once APPPATH . 'Database/Migrations/2026-12-11-100700_AddEmisorFiscalToFacturacion.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaEmisoresSnapshotYAlicuota(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();

        self::assertTrue($this->database->tableExists('facturacion_emisores'));

        foreach ([
            'empresa_id', 'cuit', 'razon_social', 'nombre_fantasia', 'domicilio', 'localidad',
            'provincia', 'codigo_postal', 'condicion_iva_id', 'ingresos_brutos',
            'inicio_actividades', 'activo', 'created_at', 'updated_at',
        ] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'facturacion_emisores'), 'Falta ' . $column);
        }

        self::assertTrue($this->database->fieldExists('cuit_emisor', 'facturacion_conexiones'));

        foreach ([
            'emisor_cuit', 'emisor_razon_social', 'emisor_domicilio', 'emisor_condicion_iva_id',
            'emisor_ingresos_brutos', 'emisor_inicio_actividades', 'emisor_cuit_certificado',
        ] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'comprobantes_venta'), 'Falta ' . $column);
        }

        self::assertTrue($this->database->fieldExists('alicuota_porcentaje', 'comprobantes_venta_detalle'));
    }

    public function testUnEmisorPorEmpresa(): void
    {
        $this->migration()->up();
        $this->database->resetDataCache();

        $this->database->table('facturacion_emisores')->insert([
            'empresa_id' => 4,
            'cuit' => '23280597864',
            'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'domicilio' => 'Concepción del Uruguay 2064',
            'localidad' => 'Oberá',
            'provincia' => 'Misiones',
            'codigo_postal' => '3360',
            'condicion_iva_id' => 1,
        ]);

        try {
            $this->database->table('facturacion_emisores')->insert([
                'empresa_id' => 4,
                'cuit' => '20111111112',
                'razon_social' => 'Duplicada',
                'domicilio' => 'Otra',
                'localidad' => 'Otra',
                'provincia' => 'Otra',
                'codigo_postal' => '0000',
                'condicion_iva_id' => 1,
            ]);
            self::fail('Una empresa no puede tener dos emisores fiscales.');
        } catch (DatabaseException) {
            self::assertSame(1, $this->database->table('facturacion_emisores')->countAllResults());
        }
    }

    public function testDownRevierteElEsquemaSinComprobantes(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertFalse($this->database->tableExists('facturacion_emisores'));
        self::assertFalse($this->database->fieldExists('cuit_emisor', 'facturacion_conexiones'));
        self::assertFalse($this->database->fieldExists('emisor_cuit', 'comprobantes_venta'));
        self::assertFalse($this->database->fieldExists('alicuota_porcentaje', 'comprobantes_venta_detalle'));
    }

    public function testDownNoBorraElSnapshotSiYaHayComprobantes(): void
    {
        $migration = $this->migration();
        $migration->up();
        $this->database->resetDataCache();
        $this->database->table('comprobantes_venta')->insert(['id' => 1, 'empresa_id' => 4]);

        try {
            $migration->down();
            self::fail('No se puede revertir el snapshot fiscal con comprobantes emitidos.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('comprobantes emitidos', $exception->getMessage());
        }

        $this->database->resetDataCache();
        self::assertTrue($this->database->fieldExists('emisor_cuit', 'comprobantes_venta'));
        self::assertTrue($this->database->tableExists('facturacion_emisores'));
    }

    private function migration(): AddEmisorFiscalToFacturacion
    {
        return new AddEmisorFiscalToFacturacion(Database::forge($this->database));
    }
}
