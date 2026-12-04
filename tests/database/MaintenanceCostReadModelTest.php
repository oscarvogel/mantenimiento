<?php

declare(strict_types=1);

use App\Infrastructure\Gerencial\CodeIgniterMaintenanceCostReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El read model de OT del resultado gerencial debe leer solo FINALIZADAS, del
 * scope autorizado y del período, y traer el costo histórico crudo. Un join o
 * un where mal escrito devuelve totales vacíos en MySQL: por eso los tipos del
 * schema SQLite replican las columnas reales (estado VARCHAR, importes DECIMAL).
 */
final class MaintenanceCostReadModelTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del read model requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->schema();
        $this->seed();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testReadsFinalizedOrdersOfThePeriodAndScopeWithTheirRawCosts(): void
    {
        $rows = (new CodeIgniterMaintenanceCostReadModel($this->database))
            ->orders(5, [10], '2026-12-01', '2026-12-31');

        $byId = array_column($rows, null, 'id');

        self::assertArrayHasKey(1, $byId);
        self::assertArrayHasKey(2, $byId);
        self::assertArrayHasKey(3, $byId);
        self::assertArrayHasKey(8, $byId);
        self::assertArrayNotHasKey(4, $byId, 'La sucursal no autorizada queda fuera.');
        self::assertArrayNotHasKey(5, $byId, 'La OT anulada queda fuera.');
        self::assertArrayNotHasKey(6, $byId, 'La OT de noviembre queda fuera del período.');
        self::assertArrayNotHasKey(7, $byId, 'Gomería es un rubro separado y no entra a mantenimiento.');

        self::assertSame('AA111AA', $byId[1]['equipo_label']);
        self::assertSame('2026-12-10', substr((string) $byId[1]['fecha_finalizacion'], 0, 10));
        self::assertSame(600.0, (float) $byId[1]['costo_mano_obra']);
        self::assertSame(300.0, (float) $byId[1]['costo_repuestos']);
        self::assertSame(1000.0, (float) $byId[1]['costo_total']);

        self::assertSame(0.0, (float) $byId[2]['costo_total'], 'El cero ambiguo se conserva como cero persistido.');
        self::assertNull($byId[3]['importe_ars'], 'La moneda extranjera sin conversión se conserva sin inventar ARS.');
        self::assertSame('BRL', $byId[3]['moneda_original']);
        self::assertSame(35000.0, (float) $byId[8]['importe_ars']);
    }

    public function testFiltersByEquipmentAndEmptyScopeReturnsNothing(): void
    {
        $model = new CodeIgniterMaintenanceCostReadModel($this->database);

        $rows = $model->orders(5, [10], '2026-12-01', '2026-12-31', null, null, 21);
        self::assertSame([3, 8], array_column($rows, 'id'));

        $rows = $model->orders(5, [10], '2026-12-01', '2026-12-31', [21]);
        self::assertSame([3, 8], array_column($rows, 'id'));

        self::assertSame([], $model->orders(5, [10], '2026-12-01', '2026-12-31', []));
    }

    public function testAnotherCompanyNeverAppears(): void
    {
        $rows = (new CodeIgniterMaintenanceCostReadModel($this->database))
            ->orders(6, [10], '2026-12-01', '2026-12-31');

        self::assertSame([], $rows);
    }

    private function schema(): void
    {
        foreach ([
            'CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, patente VARCHAR(20) NULL, codigo VARCHAR(50) NULL)',
            'CREATE TABLE ordenes_trabajo (
                id INTEGER PRIMARY KEY,
                numero VARCHAR(20),
                empresa_id INTEGER,
                sucursal_id INTEGER,
                equipo_id INTEGER,
                origen VARCHAR(30),
                estado VARCHAR(30),
                fecha_finalizacion DATETIME NULL,
                costo_mano_obra DECIMAL(14,2) DEFAULT 0,
                costo_repuestos DECIMAL(14,2) DEFAULT 0,
                otros_costos DECIMAL(14,2) DEFAULT 0,
                costo_total DECIMAL(14,2) DEFAULT 0,
                moneda_original CHAR(3) NULL,
                importe_original DECIMAL(15,2) NULL,
                tipo_cambio_ars DECIMAL(18,6) NULL,
                fecha_tipo_cambio DATE NULL,
                origen_tipo_cambio VARCHAR(32) NULL,
                importe_ars DECIMAL(15,2) NULL
            )',
        ] as $sql) {
            $this->database->query($sql);
        }
    }

    private function seed(): void
    {
        $this->database->table('equipos')->insertBatch([
            ['id' => 20, 'empresa_id' => 5, 'patente' => 'AA111AA', 'codigo' => 'T-01'],
            ['id' => 21, 'empresa_id' => 5, 'patente' => 'BB222BB', 'codigo' => 'T-02'],
            ['id' => 22, 'empresa_id' => 5, 'patente' => 'CC333CC', 'codigo' => 'T-03'],
        ]);

        $this->database->table('ordenes_trabajo')->insertBatch([
            $this->order(1, 20, 10, 'FINALIZADA', '2026-12-10 12:00:00', 'PREVENTIVO', 600, 300, 100, 1000),
            $this->order(2, 20, 10, 'FINALIZADA', '2026-12-11 12:00:00', 'CORRECTIVO', 0, 0, 0, 0),
            $this->order(3, 21, 10, 'FINALIZADA', '2026-12-12 12:00:00', 'CORRECTIVO', 0, 0, 100, 100, [
                'moneda_original' => 'BRL', 'importe_original' => 100, 'importe_ars' => null,
            ]),
            $this->order(4, 22, 11, 'FINALIZADA', '2026-12-13 12:00:00', 'PREVENTIVO', 100, 0, 0, 100),
            $this->order(5, 20, 10, 'ANULADA', '2026-12-14 12:00:00', 'CORRECTIVO', 100, 0, 0, 100),
            $this->order(6, 20, 10, 'FINALIZADA', '2026-11-30 12:00:00', 'PREVENTIVO', 100, 0, 0, 100),
            $this->order(7, 20, 10, 'FINALIZADA', '2026-12-15 12:00:00', 'GOMERIA', 100, 0, 0, 100),
            $this->order(8, 21, 10, 'FINALIZADA', '2026-12-16 12:00:00', 'CORRECTIVO', 0, 0, 100, 100, [
                'moneda_original' => 'BRL', 'importe_original' => 100, 'tipo_cambio_ars' => 350, 'importe_ars' => 35000,
            ]),
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function order(
        int $id,
        int $equipmentId,
        int $branchId,
        string $state,
        string $finishedAt,
        string $origin,
        float $labor,
        float $parts,
        float $other,
        float $total,
        array $overrides = [],
    ): array {
        return $overrides + [
            'id' => $id,
            'numero' => 'OT-' . $id,
            'empresa_id' => 5,
            'sucursal_id' => $branchId,
            'equipo_id' => $equipmentId,
            'origen' => $origin,
            'estado' => $state,
            'fecha_finalizacion' => $finishedAt,
            'costo_mano_obra' => $labor,
            'costo_repuestos' => $parts,
            'otros_costos' => $other,
            'costo_total' => $total,
            'moneda_original' => null,
            'importe_original' => null,
            'tipo_cambio_ars' => null,
            'fecha_tipo_cambio' => null,
            'origen_tipo_cambio' => null,
            'importe_ars' => null,
        ];
    }
}
