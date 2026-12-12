<?php

declare(strict_types=1);

use App\Database\Migrations\CreateComprobantesVentaViajes;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Vínculo comprobante ↔ tramo (H3c). El único (`empresa_id`, `tramo_id`) es la
 * invariante que impide facturar dos veces el mismo tramo; `down()` no revierte
 * si ya hay vínculos.
 */
final class CreateComprobantesVentaViajesMigrationTest extends TestCase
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
        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT)');
        $this->database->query('CREATE UNIQUE INDEX uq_clientes_empresa_id ON clientes (empresa_id, id)');
        $this->database->query('CREATE TABLE comprobantes_venta (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE viajes_operativos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL)');
        $this->database->query('CREATE UNIQUE INDEX uq_viajes_operativos_empresa_id ON viajes_operativos (empresa_id, id)');
        $this->database->query(
            'CREATE TABLE viaje_operativo_tramos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, viaje_id INTEGER NOT NULL)'
        );
        $this->database->query('CREATE UNIQUE INDEX uq_viaje_operativo_tramos_empresa_id ON viaje_operativo_tramos (empresa_id, id)');

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'TSA'],
            ['id' => 8, 'razon_social' => 'Otra'],
        ]);
        $this->database->table('clientes')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'nombre' => 'Cliente 7'],
            ['id' => 2, 'empresa_id' => 8, 'nombre' => 'Cliente 8'],
        ]);
        $this->database->table('comprobantes_venta')->insertBatch([
            ['id' => 100, 'empresa_id' => 7],
            ['id' => 200, 'empresa_id' => 8],
        ]);
        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 7],
            ['id' => 2, 'empresa_id' => 8],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 11, 'empresa_id' => 7, 'viaje_id' => 1],
            ['id' => 21, 'empresa_id' => 8, 'viaje_id' => 2],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-12-100000_CreateComprobantesVentaViajes.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaLaTablaConSusColumnasEIndices(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('comprobantes_venta_viajes'));

        foreach ([
            'id', 'empresa_id', 'comprobante_id', 'viaje_id', 'tramo_id', 'cliente_id',
            'importe_facturado', 'created_at',
        ] as $column) {
            self::assertTrue($this->database->fieldExists($column, 'comprobantes_venta_viajes'), 'Falta la columna ' . $column);
        }

        $indexes = $this->database->getIndexData('comprobantes_venta_viajes');
        self::assertSame(['empresa_id', 'tramo_id'], $indexes['uq_comprobantes_venta_viajes_tramo']->fields);
        self::assertArrayHasKey('idx_comprobantes_venta_viajes_viaje', $indexes);
        self::assertArrayHasKey('idx_comprobantes_venta_viajes_comprobante', $indexes);
    }

    public function testUnTramoSeVinculaUnaSolaVezPorEmpresa(): void
    {
        $this->migration()->up();

        $this->database->table('comprobantes_venta_viajes')->insert($this->row());
        self::assertSame(1, $this->database->table('comprobantes_venta_viajes')->countAllResults());

        try {
            $this->database->table('comprobantes_venta_viajes')->insert($this->row());
            self::fail('Un tramo no puede estar vinculado dos veces en la misma empresa.');
        } catch (DatabaseException) {
            self::assertSame(1, $this->database->table('comprobantes_venta_viajes')->countAllResults());
        }

        // El mismo id de tramo en otra empresa es otro scope y se permite.
        $this->database->table('comprobantes_venta_viajes')->insert([
            'empresa_id' => 8,
            'comprobante_id' => 200,
            'viaje_id' => 2,
            'tramo_id' => 11,
            'cliente_id' => 2,
            'importe_facturado' => '500.00',
        ]);
        self::assertSame(2, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testDownNoRevierteSiHayVinculos(): void
    {
        $migration = $this->migration();
        $migration->up();
        $this->database->table('comprobantes_venta_viajes')->insert($this->row());

        try {
            $migration->down();
            self::fail('No se revierte la tabla con tramos facturados.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('tramos facturados', $exception->getMessage());
        }

        self::assertTrue($this->database->tableExists('comprobantes_venta_viajes'));
    }

    public function testDownEliminaLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        self::assertFalse($this->database->tableExists('comprobantes_venta_viajes'));

        $migration->up();
        self::assertTrue($this->database->tableExists('comprobantes_venta_viajes'));
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return [
            'empresa_id' => 7,
            'comprobante_id' => 100,
            'viaje_id' => 1,
            'tramo_id' => 11,
            'cliente_id' => 1,
            'importe_facturado' => '1000.00',
            'created_at' => '2026-12-12 10:00:00',
        ];
    }

    private function migration(): CreateComprobantesVentaViajes
    {
        return new CreateComprobantesVentaViajes(Database::forge($this->database));
    }
}
