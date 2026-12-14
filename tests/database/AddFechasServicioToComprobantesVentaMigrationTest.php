<?php

declare(strict_types=1);

use App\Database\Migrations\AddFechasServicioToComprobantesVenta;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * La migración de H4 agrega el período del servicio y el vencimiento del pago
 * al comprobante (campos obligatorios de ARCA con concepto 2 o 3). Es
 * aditiva, nullable e idempotente, y `down()` la revierte.
 */
final class AddFechasServicioToComprobantesVentaMigrationTest extends TestCase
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
            'CREATE TABLE comprobantes_venta ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, concepto INT NOT NULL)'
        );
        $this->database->table('comprobantes_venta')->insert(['id' => 1, 'empresa_id' => 4, 'concepto' => 1]);

        require_once APPPATH . 'Database/Migrations/2026-12-14-100000_AddFechasServicioToComprobantesVenta.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAgregaLasTresFechasYEsIdempotente(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();

        foreach (['fecha_servicio_desde', 'fecha_servicio_hasta', 'fecha_vencimiento_pago'] as $columna) {
            self::assertTrue($this->database->fieldExists($columna, 'comprobantes_venta'), 'Falta ' . $columna);
        }

        $existente = $this->database->table('comprobantes_venta')->where('id', 1)->get()->getRowArray();
        self::assertNotNull($existente);
        self::assertNull($existente['fecha_servicio_desde']);
        self::assertNull($existente['fecha_servicio_hasta']);
        self::assertNull($existente['fecha_vencimiento_pago']);
    }

    public function testDownEliminaLasFechasSinTocarElComprobante(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        foreach (['fecha_servicio_desde', 'fecha_servicio_hasta', 'fecha_vencimiento_pago'] as $columna) {
            self::assertFalse($this->database->fieldExists($columna, 'comprobantes_venta'), 'Sobró ' . $columna);
        }

        self::assertSame(1, $this->database->table('comprobantes_venta')->countAllResults());
    }

    private function migration(): AddFechasServicioToComprobantesVenta
    {
        return new AddFechasServicioToComprobantesVenta(Database::forge($this->database));
    }
}
