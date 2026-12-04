<?php

declare(strict_types=1);

use App\Application\Trips\ClosedTripResultFilters;
use App\Infrastructure\Trips\CodeIgniterClosedTripResultReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El read model del resultado gerencial tiene que leer solo viajes cerrados,
 * de la empresa y sucursal autorizadas, con sus fletes, costos y asignaciones
 * crudos. La regla de margen no vive acá, pero un join o un agregado mal
 * escrito devuelve totales silenciosamente vacíos: esta prueba lo cubre.
 */
final class ClosedTripResultReadModelTest extends TestCase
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

    public function testReadsClosedTripsOfTheScopeAndPeriodWithTheirRawInputs(): void
    {
        $model = new CodeIgniterClosedTripResultReadModel($this->database);
        $rows = $model->trips(5, [10], new ClosedTripResultFilters('2026-12-01', '2026-12-31'));

        self::assertCount(2, $rows, 'Solo entran los viajes FINALIZADOS de la sucursal 10 en diciembre.');
        $byId = array_column($rows, null, 'id');
        self::assertArrayNotHasKey(3, $byId, 'El viaje cerrado en noviembre queda fuera del período.');
        self::assertArrayNotHasKey(4, $byId, 'El viaje en curso no tiene resultado.');
        self::assertArrayNotHasKey(5, $byId, 'El viaje de otra sucursal queda fuera del scope.');

        $first = $byId[1];
        self::assertSame('Central', $first['sucursal']);
        self::assertSame('AA111AA', $first['tractor']);
        self::assertSame(20, $first['tractor_id'], 'El cruce con mantenimiento usa el ID del equipo, no la patente.');
        self::assertCount(1, $first['drivers']);
        self::assertSame(3, $first['drivers'][0]['empleado_id']);
        self::assertSame(10.0, $first['drivers'][0]['master_percentage']);
        self::assertSame(1000.0, $first['legs'][0]['flete_facturacion_ars']);
        self::assertSame(800.0, $first['legs'][0]['flete_liquidacion_ars']);
        self::assertSame(30.0, $first['legs'][0]['toneladas']);
        self::assertSame('Cliente A', $first['legs'][0]['cliente']);
        self::assertSame(100.0, $first['fuel_ars']);
        self::assertSame(50.0, $first['fuel_liters']);
        self::assertSame(50.0, $first['expenses_ars']);
        self::assertSame([['empleado_id' => 3, 'importe_ars' => 20.0]], $first['other_earnings']);

        $second = $byId[2];
        self::assertNull($second['legs'][0]['flete_facturacion_ars'], 'La facturación incompleta se conserva como null.');
        self::assertSame(500.0, $second['legs'][0]['flete_liquidacion_ars']);
        self::assertSame(10.0, $second['fuel_ars']);
        self::assertSame(5.0, $second['expenses_ars']);
    }

    public function testCountsFuelLoadsWithoutPriceInsteadOfInventingACost(): void
    {
        $this->database->table('viaje_operativo_combustible')->insert([
            'id' => 12,
            'viaje_id' => 1,
            'empresa_id' => 5,
            'importe_ars' => null,
            'litros' => 40,
            'deleted_at' => null,
        ]);

        $model = new CodeIgniterClosedTripResultReadModel($this->database);
        $rows = $model->trips(5, [10], new ClosedTripResultFilters('2026-12-01', '2026-12-31'));
        $byId = array_column($rows, null, 'id');

        self::assertSame(1, $byId[1]['fuel_without_price']);
        self::assertSame(90.0, $byId[1]['fuel_liters']);
        self::assertSame(100.0, $byId[1]['fuel_ars'], 'La carga sin precio no suma al importe.');
    }

    public function testFilterOptionsStayInsideTheScope(): void
    {
        $model = new CodeIgniterClosedTripResultReadModel($this->database);
        $options = $model->options(5, [10]);

        self::assertSame(['Central'], array_column($options['branches'], 'name'));
        self::assertSame(['AA111AA'], array_column($options['equipment'], 'label'));
        self::assertSame(['Juan Pérez'], array_column($options['drivers'], 'label'));
        self::assertSame(['Cliente A'], array_column($options['customers'], 'label'));
    }

    private function schema(): void
    {
        foreach ([
            'CREATE TABLE viajes_operativos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, numero INTEGER, estado VARCHAR(20), fecha_salida_real DATETIME NULL, fecha_regreso_real DATETIME NULL, km_salida INTEGER NULL, km_regreso INTEGER NULL)',
            'CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo VARCHAR(20), nombre VARCHAR(150), estado INTEGER, deleted_at DATETIME NULL)',
            'CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, patente VARCHAR(20) NULL, codigo VARCHAR(50) NULL)',
            'CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre VARCHAR(100), apellido VARCHAR(100) NULL)',
            'CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre VARCHAR(150))',
            'CREATE TABLE viaje_operativo_asignaciones (id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, rol VARCHAR(20), equipo_id INTEGER NULL, empleado_id INTEGER NULL, desde DATETIME, hasta DATETIME NULL, porcentaje_liquidacion DECIMAL(5,2) NULL)',
            'CREATE TABLE viaje_operativo_tramos (id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, orden INTEGER, cliente_id INTEGER NULL, origen VARCHAR(200), destino VARCHAR(200), toneladas DECIMAL(14,2) NULL, flete_facturacion_ars DECIMAL(18,4) NULL, flete_liquidacion_ars DECIMAL(18,4) NULL, anulado_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_combustible (id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, importe_ars DECIMAL(18,4) NULL, litros DECIMAL(12,2), deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_gastos (id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, importe_ars DECIMAL(18,4), deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_otros_haberes (id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, empleado_id INTEGER, importe_ars DECIMAL(18,4), deleted_at DATETIME NULL)',
            'CREATE TABLE viajes_porcentajes_liquidacion_chofer (id INTEGER PRIMARY KEY, empresa_id INTEGER, empleado_id INTEGER, porcentaje DECIMAL(5,2), vigente_desde DATE, vigente_hasta DATE NULL, activo INTEGER)',
            'CREATE TABLE viajes_porcentaje_liquidacion_defecto (id INTEGER PRIMARY KEY, empresa_id INTEGER, porcentaje DECIMAL(5,2))',
        ] as $sql) {
            $this->database->query($sql);
        }
    }

    private function seed(): void
    {
        $this->database->table('sucursales')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'nombre' => 'Central', 'estado' => 1, 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 5, 'nombre' => 'Otra', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('equipos')->insert(['id' => 20, 'empresa_id' => 5, 'patente' => 'AA111AA', 'codigo' => 'T-01']);
        $this->database->table('empleados')->insert(['id' => 3, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez']);
        $this->database->table('clientes')->insert(['id' => 1, 'empresa_id' => 5, 'nombre' => 'Cliente A']);
        $this->database->table('viajes_porcentajes_liquidacion_chofer')->insert([
            'id' => 1, 'empresa_id' => 5, 'empleado_id' => 3, 'porcentaje' => 10.0,
            'vigente_desde' => '2026-01-01', 'vigente_hasta' => null, 'activo' => 1,
        ]);

        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 7, 'estado' => 'FINALIZADO', 'fecha_salida_real' => '2026-11-28 08:00:00', 'fecha_regreso_real' => '2026-12-01 18:00:00', 'km_salida' => 1000, 'km_regreso' => 1500],
            ['id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 8, 'estado' => 'FINALIZADO', 'fecha_salida_real' => '2026-11-29 08:00:00', 'fecha_regreso_real' => '2026-12-02 12:00:00', 'km_salida' => 2000, 'km_regreso' => 2400],
            ['id' => 3, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 9, 'estado' => 'FINALIZADO', 'fecha_salida_real' => '2026-11-10 08:00:00', 'fecha_regreso_real' => '2026-11-15 12:00:00', 'km_salida' => 100, 'km_regreso' => 200],
            ['id' => 4, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 10, 'estado' => 'EN_CURSO', 'fecha_salida_real' => '2026-12-03 08:00:00', 'fecha_regreso_real' => null, 'km_salida' => 300, 'km_regreso' => null],
            ['id' => 5, 'empresa_id' => 5, 'sucursal_id' => 11, 'numero' => 11, 'estado' => 'FINALIZADO', 'fecha_salida_real' => '2026-12-01 08:00:00', 'fecha_regreso_real' => '2026-12-03 12:00:00', 'km_salida' => 100, 'km_regreso' => 200],
        ]);

        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 20, 'empleado_id' => null, 'desde' => '2026-11-28 08:00:00'],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 3, 'desde' => '2026-11-28 08:00:00'],
            ['id' => 3, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 20, 'empleado_id' => null, 'desde' => '2026-11-29 08:00:00'],
            ['id' => 4, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 3, 'desde' => '2026-11-29 08:00:00'],
        ]);

        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'cliente_id' => 1, 'origen' => 'Posadas', 'destino' => 'Córdoba', 'toneladas' => 30.0, 'flete_facturacion_ars' => 1000.0, 'flete_liquidacion_ars' => 800.0, 'anulado_at' => null],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'cliente_id' => 1, 'origen' => 'Rosario', 'destino' => 'Mendoza', 'toneladas' => null, 'flete_facturacion_ars' => null, 'flete_liquidacion_ars' => 500.0, 'anulado_at' => null],
        ]);

        $this->database->table('viaje_operativo_combustible')->insertBatch([
            ['id' => 10, 'viaje_id' => 1, 'empresa_id' => 5, 'importe_ars' => 100.0, 'litros' => 50.0, 'deleted_at' => null],
            ['id' => 11, 'viaje_id' => 2, 'empresa_id' => 5, 'importe_ars' => 10.0, 'litros' => 5.0, 'deleted_at' => null],
        ]);
        $this->database->table('viaje_operativo_gastos')->insertBatch([
            ['id' => 20, 'viaje_id' => 1, 'empresa_id' => 5, 'importe_ars' => 50.0, 'deleted_at' => null],
            ['id' => 21, 'viaje_id' => 2, 'empresa_id' => 5, 'importe_ars' => 5.0, 'deleted_at' => null],
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insert([
            'id' => 30, 'viaje_id' => 1, 'empresa_id' => 5, 'empleado_id' => 3, 'importe_ars' => 20.0, 'deleted_at' => null,
        ]);
    }
}
