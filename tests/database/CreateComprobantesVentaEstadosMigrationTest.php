<?php

declare(strict_types=1);

use App\Database\Migrations\CreateComprobantesVentaEstados;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CreateComprobantesVentaEstadosMigrationTest extends TestCase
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
        $this->database->table('comprobantes_venta')->insert(['id' => 1, 'empresa_id' => 7]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100500_CreateComprobantesVentaEstados.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaLaTrazaSinUpdatedAtYConSuIndiceDeHistorial(): void
    {
        $migration = new CreateComprobantesVentaEstados(Database::forge($this->database));
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('comprobantes_venta_estados'));
        foreach (['id', 'comprobante_id', 'estado', 'fecha', 'codigo', 'detalle'] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'comprobantes_venta_estados'), 'Falta la columna ' . $column);
        }
        self::assertFalse($this->database->fieldExists('updated_at', 'comprobantes_venta_estados'));

        $indexes = $this->database->getIndexData('comprobantes_venta_estados');
        self::assertSame(
            ['comprobante_id', 'fecha'],
            $indexes['idx_comprobantes_venta_estados_historial']->fields,
        );

        $this->database->table('comprobantes_venta_estados')->insert([
            'comprobante_id' => 1,
            'estado' => 'AUTORIZADO',
            'fecha' => '2026-12-11 10:00:00',
            'codigo' => 'A',
            'detalle' => 'Aprobado',
        ]);
        self::assertSame(1, $this->database->table('comprobantes_venta_estados')->countAllResults());
    }

    public function testDownEsSeguroConLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVentaEstados(Database::forge($this->database));
        $migration->up();
        $this->database->table('comprobantes_venta_estados')->insert([
            'comprobante_id' => 1,
            'estado' => 'RECHAZADO',
            'fecha' => '2026-12-11 10:00:00',
        ]);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function testDownEliminaLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVentaEstados(Database::forge($this->database));
        $migration->up();
        $migration->down();
        self::assertFalse($this->database->tableExists('comprobantes_venta_estados'));

        $migration->up();
        self::assertTrue($this->database->tableExists('comprobantes_venta_estados'));
    }
}
