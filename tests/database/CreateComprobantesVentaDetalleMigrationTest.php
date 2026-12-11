<?php

declare(strict_types=1);

use App\Database\Migrations\CreateComprobantesVentaDetalle;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CreateComprobantesVentaDetalleMigrationTest extends TestCase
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
        $this->database->query('CREATE TABLE comprobantes_venta (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE facturacion_referencias_contables (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->table('comprobantes_venta')->insert(['id' => 1, 'empresa_id' => 7]);
        $this->database->table('facturacion_referencias_contables')->insert(['id' => 1, 'empresa_id' => 7]);
        $this->database->table('equipos')->insert(['id' => 1, 'empresa_id' => 7]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100400_CreateComprobantesVentaDetalle.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaLaTablaConSuUnicidadPorComprobanteYSecuencia(): void
    {
        $migration = new CreateComprobantesVentaDetalle(Database::forge($this->database));
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('comprobantes_venta_detalle'));
        foreach (['id', 'comprobante_id', 'secuencia', 'descripcion', 'cantidad', 'precio_unitario', 'importe', 'alicuota_iva_id', 'equipo_id'] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'comprobantes_venta_detalle'), 'Falta la columna ' . $column);
        }

        $indexes = $this->database->getIndexData('comprobantes_venta_detalle');
        self::assertSame(
            ['comprobante_id', 'secuencia'],
            $indexes['uq_comprobantes_venta_detalle_secuencia']->fields,
        );

        $this->database->table('comprobantes_venta_detalle')->insert($this->row(1));
        $this->database->table('comprobantes_venta_detalle')->insert($this->row(2));
        self::assertSame(2, $this->database->table('comprobantes_venta_detalle')->countAllResults());

        try {
            $this->database->table('comprobantes_venta_detalle')->insert($this->row(1));
            self::fail('No se puede repetir la secuencia dentro del comprobante.');
        } catch (DatabaseException) {
            self::assertSame(2, $this->database->table('comprobantes_venta_detalle')->countAllResults());
        }
    }

    public function testDownEsSeguroConLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVentaDetalle(Database::forge($this->database));
        $migration->up();
        $this->database->table('comprobantes_venta_detalle')->insert($this->row(1));

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function testDownEliminaLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVentaDetalle(Database::forge($this->database));
        $migration->up();
        $migration->down();
        self::assertFalse($this->database->tableExists('comprobantes_venta_detalle'));

        $migration->up();
        self::assertTrue($this->database->tableExists('comprobantes_venta_detalle'));
    }

    /** @return array<string, mixed> */
    private function row(int $sequence): array
    {
        return [
            'comprobante_id' => 1,
            'secuencia' => $sequence,
            'descripcion' => 'Servicio de mantenimiento',
            'cantidad' => '1.0000',
            'precio_unitario' => '100.0000',
            'importe' => '100.00',
            'alicuota_iva_id' => 1,
            'equipo_id' => 1,
        ];
    }
}
