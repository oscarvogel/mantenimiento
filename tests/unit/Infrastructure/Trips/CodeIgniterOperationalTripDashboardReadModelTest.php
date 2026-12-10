<?php

declare(strict_types=1);

use App\Application\Trips\OperationalTripFilters;
use App\Infrastructure\Trips\CodeIgniterOperationalTripDashboardReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterOperationalTripDashboardReadModelTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La regresión del tablero de viajes requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT, nombre TEXT, estado INTEGER, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT, patente TEXT)');
        $this->database->query('CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, apellido TEXT)');
        $this->database->query('CREATE TABLE viajes_operativos (
            id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, numero INTEGER, estado TEXT,
            fecha_salida_planificada TEXT, fecha_regreso_planificada TEXT, fecha_salida_real TEXT NULL,
            fecha_regreso_real TEXT NULL, km_salida INTEGER NULL, km_regreso INTEGER NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_combustible (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, litros REAL,
            destino TEXT NOT NULL DEFAULT \'TRACTOR\', importe_ars REAL NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_gastos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, importe_ars REAL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_tramos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, orden INTEGER, cliente_id INTEGER NULL, origen TEXT, destino TEXT, flete_facturacion_ars REAL, anulado_at TEXT NULL, anulado_por INTEGER NULL, motivo_anulacion TEXT NULL
        )');
        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)');
        $this->database->table('clientes')->insertBatch([
            ['id' => 3, 'empresa_id' => 5, 'nombre' => 'Cliente Sur'],
            ['id' => 4, 'empresa_id' => 5, 'nombre' => 'Agro Norte'],
        ]);
        $this->database->query('CREATE TABLE viaje_operativo_asignaciones (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, rol TEXT,
            equipo_id INTEGER NULL, empleado_id INTEGER NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_paradas (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, orden INTEGER, ubicacion TEXT
        )');
        // Tipos reales de la migración 2026-12-03 (INT / DECIMAL(18,4) / DATETIME).
        $this->database->query('CREATE TABLE viaje_operativo_liquidaciones (
            id INTEGER PRIMARY KEY, empresa_id INT NOT NULL, sucursal_id INT NOT NULL, viaje_id INT NOT NULL,
            empleado_id INT NOT NULL, fecha_pago DATETIME NOT NULL, comision_ars DECIMAL(18,4) DEFAULT 0,
            otros_haberes_ars DECIMAL(18,4) DEFAULT 0, gastos_chofer_ars DECIMAL(18,4) DEFAULT 0,
            anticipos_ars DECIMAL(18,4) DEFAULT 0, caja_ars DECIMAL(18,4) DEFAULT 0, total_ars DECIMAL(18,4) DEFAULT 0,
            medio_pago_id INT NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL,
            pagado_por INT NOT NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
            anulado_at DATETIME NULL, anulado_por INT NULL, motivo_anulacion VARCHAR(500) NULL
        )');

        $this->database->table('sucursales')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'codigo' => 'AR', 'nombre' => 'Argentina', 'estado' => 1, 'deleted_at' => null],
            ['id' => 20, 'empresa_id' => 5, 'codigo' => 'BR', 'nombre' => 'Brasil', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 7, 'empresa_id' => 5, 'codigo' => 'T01', 'patente' => 'AA111AA'],
            ['id' => 8, 'empresa_id' => 5, 'codigo' => 'T02', 'patente' => 'BB222BB'],
        ]);
        $this->database->table('empleados')->insert([
            'id' => 11, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez',
        ]);
        $this->database->table('viajes_operativos')->insertBatch([
            [
                'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 11, 'estado' => 'EN_CURSO',
                'fecha_salida_planificada' => '2026-10-01 08:00:00', 'fecha_regreso_planificada' => '2026-10-03 18:00:00',
                'fecha_salida_real' => '2026-10-01 08:00:00', 'fecha_regreso_real' => null,
                'km_salida' => 1000, 'km_regreso' => null,
            ],
            [
                'id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 12, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-10-10 08:00:00', 'fecha_regreso_planificada' => '2026-10-11 18:00:00',
                'fecha_salida_real' => '2026-10-10 08:00:00', 'fecha_regreso_real' => '2026-10-11 18:00:00',
                'km_salida' => 1000, 'km_regreso' => 1600,
            ],
            [
                'id' => 3, 'empresa_id' => 5, 'sucursal_id' => 20, 'numero' => 13, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-10-12 08:00:00', 'fecha_regreso_planificada' => '2026-10-13 18:00:00',
                'fecha_salida_real' => '2026-10-12 08:00:00', 'fecha_regreso_real' => '2026-10-13 18:00:00',
                'km_salida' => 500, 'km_regreso' => 900,
            ],
            [
                'id' => 4, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 14, 'estado' => 'CANCELADO',
                'fecha_salida_planificada' => '2026-10-15 08:00:00', 'fecha_regreso_planificada' => '2026-10-16 18:00:00',
                'fecha_salida_real' => null, 'fecha_regreso_real' => null,
                'km_salida' => null, 'km_regreso' => null,
            ],
        ]);
        $this->database->table('viaje_operativo_combustible')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'litros' => 100, 'importe_ars' => 100000],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'litros' => 300, 'importe_ars' => 300000],
            ['id' => 3, 'viaje_id' => 3, 'empresa_id' => 5, 'litros' => 50, 'importe_ars' => 50000],
        ]);
        $this->database->table('viaje_operativo_gastos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'importe_ars' => 50000],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'importe_ars' => 100000],
            ['id' => 3, 'viaje_id' => 3, 'empresa_id' => 5, 'importe_ars' => 20000],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'flete_facturacion_ars' => 500000],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 4, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'flete_facturacion_ars' => 900000],
            ['id' => 3, 'viaje_id' => 3, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'flete_facturacion_ars' => 300000],
            ['id' => 4, 'viaje_id' => 4, 'empresa_id' => 5, 'cliente_id' => null, 'orden' => 1, 'origen' => 'Santa Fe', 'destino' => 'Rosario', 'flete_facturacion_ars' => 0],
            ['id' => 5, 'viaje_id' => 4, 'empresa_id' => 5, 'cliente_id' => null, 'orden' => 2, 'origen' => 'Rosario', 'destino' => 'Bahía Blanca', 'flete_facturacion_ars' => 0],
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'rol' => 'TRACTOR', 'equipo_id' => 7, 'empleado_id' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11],
            ['id' => 3, 'viaje_id' => 2, 'empresa_id' => 5, 'rol' => 'TRACTOR', 'equipo_id' => 8, 'empleado_id' => null],
        ]);
        $this->database->table('viaje_operativo_paradas')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'orden' => 1, 'ubicacion' => 'Rosario'],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'orden' => 2, 'ubicacion' => 'Córdoba'],
            ['id' => 3, 'viaje_id' => 2, 'empresa_id' => 5, 'orden' => 1, 'ubicacion' => 'Córdoba'],
            ['id' => 4, 'viaje_id' => 2, 'empresa_id' => 5, 'orden' => 2, 'ubicacion' => 'Mendoza'],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testTripsReturnsAggregatedCostsAndRespectsScope(): void
    {
        $readModel = new CodeIgniterOperationalTripDashboardReadModel($this->database);

        $rows = $readModel->trips(5, [10], new OperationalTripFilters());
        self::assertCount(3, $rows);
        $byId = array_column($rows, null, 'id');
        self::assertSame(100.0, $byId[1]['litros']);
        self::assertSame(100000.0, $byId[1]['combustible_ars']);
        self::assertSame(50000.0, $byId[1]['gastos_ars']);
        self::assertSame(500000.0, $byId[1]['flete_facturacion_ars']);
        self::assertSame(300.0, $byId[2]['litros']);

        // Una carga sin precio suma litros pero no costo; una quitada no suma nada.
        $this->database->table('viaje_operativo_combustible')->insertBatch([
            ['id' => 4, 'viaje_id' => 1, 'empresa_id' => 5, 'litros' => 40, 'destino' => 'TRACTOR', 'importe_ars' => null, 'deleted_at' => null],
            ['id' => 5, 'viaje_id' => 1, 'empresa_id' => 5, 'litros' => 999, 'destino' => 'TRACTOR', 'importe_ars' => 999999, 'deleted_at' => '2026-10-02 10:00:00'],
            ['id' => 6, 'viaje_id' => 1, 'empresa_id' => 5, 'litros' => 60, 'destino' => 'CAMARA_FRIA', 'importe_ars' => 60000, 'deleted_at' => null],
            ['id' => 7, 'viaje_id' => 1, 'empresa_id' => 5, 'litros' => 10, 'destino' => 'UREA', 'importe_ars' => 10000, 'deleted_at' => null],
        ]);
        $this->database->table('viaje_operativo_gastos')->insert(['id' => 4, 'viaje_id' => 1, 'empresa_id' => 5, 'importe_ars' => 777777, 'deleted_at' => '2026-10-02 10:00:00']);
        $trip1 = array_column($readModel->trips(5, [10], new OperationalTripFilters()), null, 'id')[1];
        self::assertSame(210.0, $trip1['litros']);
        self::assertSame(140.0, $trip1['litros_tractor']);
        self::assertSame(60.0, $trip1['litros_camara_fria']);
        self::assertSame(10.0, $trip1['litros_urea']);
        self::assertSame(170000.0, $trip1['combustible_ars']);
        self::assertSame(50000.0, $trip1['gastos_ars']);
        self::assertNull($byId[4]['km_regreso']);

        self::assertCount(1, $readModel->trips(5, [20], new OperationalTripFilters()));
        self::assertCount(1, $readModel->trips(5, null, new OperationalTripFilters(branchId: 20)));
        self::assertSame([], $readModel->trips(5, [], new OperationalTripFilters()));
    }

    public function testDetailsReturnsEquipmentDriversAndRouteForCurrentTrips(): void
    {
        $details = (new CodeIgniterOperationalTripDashboardReadModel($this->database))->details(5, [1, 2]);

        self::assertSame('AA111AA · T01', $details[1]['tractor']);
        self::assertSame(['Juan Pérez'], $details[1]['choferes']);
        self::assertSame('Rosario', $details[1]['origen']);
        self::assertSame('Córdoba', $details[1]['destino']);
        self::assertSame(2, $details[1]['paradas']);
        self::assertSame(1, $details[1]['tramos']);
        self::assertSame('BB222BB · T02', $details[2]['tractor']);
        self::assertSame('Córdoba', $details[2]['origen']);
        self::assertSame('Mendoza', $details[2]['destino']);
        self::assertSame([], (new CodeIgniterOperationalTripDashboardReadModel($this->database))->details(5, []));
    }

    public function testTheRouteComesFromTheLegsEvenWithoutStops(): void
    {
        // El viaje 4 no tiene paradas registradas: el recorrido tiene que salir
        // de sus tramos, que son obligatorios.
        $details = (new CodeIgniterOperationalTripDashboardReadModel($this->database))->details(5, [4]);

        self::assertSame('Santa Fe', $details[4]['origen']);
        self::assertSame('Bahía Blanca', $details[4]['destino']);
        self::assertSame(0, $details[4]['paradas']);
        self::assertSame(2, $details[4]['tramos']);
    }

    public function testTheStopsCompleteTheRouteOnlyWhenThereAreNoLegs(): void
    {
        // Un viaje sin tramos conserva el recorrido de sus paradas.
        $this->database->table('viaje_operativo_tramos')->where('viaje_id', 2)->delete();
        $details = (new CodeIgniterOperationalTripDashboardReadModel($this->database))->details(5, [2]);

        self::assertSame('Córdoba', $details[2]['origen']);
        self::assertSame('Mendoza', $details[2]['destino']);
        self::assertSame(2, $details[2]['paradas']);
        self::assertSame(0, $details[2]['tramos']);
    }

    public function testBranchesRespectsCompanyAndBranchScope(): void
    {
        $readModel = new CodeIgniterOperationalTripDashboardReadModel($this->database);

        self::assertSame([
            ['id' => 10, 'code' => 'AR', 'name' => 'Argentina'],
        ], $readModel->branches(5, [10]));
        self::assertSame([], $readModel->branches(5, []));
        self::assertSame([], $readModel->branches(6, null));
    }

    public function testFiltersByTruckCustomerAndDriver(): void
    {
        $readModel = new CodeIgniterOperationalTripDashboardReadModel($this->database);
        $ids = static fn (array $rows): array => array_column($rows, 'id');

        self::assertSame([1], $ids($readModel->trips(5, null, new OperationalTripFilters(equipmentId: 7))));
        self::assertSame([2], $ids($readModel->trips(5, null, new OperationalTripFilters(equipmentId: 8))));
        self::assertSame([1, 3], $ids($readModel->trips(5, null, new OperationalTripFilters(customerId: 3))));
        self::assertSame([1], $ids($readModel->trips(5, [10], new OperationalTripFilters(customerId: 3))));
        self::assertSame([1], $ids($readModel->trips(5, null, new OperationalTripFilters(driverId: 11))));
        self::assertSame([], $readModel->trips(5, null, new OperationalTripFilters(equipmentId: 8, customerId: 3)));
        // El chofer no es un camión: el id 11 como equipo no trae nada.
        self::assertSame([], $readModel->trips(5, null, new OperationalTripFilters(equipmentId: 11)));
    }

    public function testPaidSettlementTripIdsKeepsOnlyActivePaymentsOfTheCompany(): void
    {
        $payment = static fn (int $id, int $empresaId, int $viajeId, ?string $anuladoAt): array => [
            'id' => $id, 'empresa_id' => $empresaId, 'sucursal_id' => 10, 'viaje_id' => $viajeId,
            'empleado_id' => 11, 'fecha_pago' => '2026-12-01 10:00:00', 'pagado_por' => 1,
            'anulado_at' => $anuladoAt,
        ];
        $this->database->table('viaje_operativo_liquidaciones')->insertBatch([
            $payment(1, 5, 1, null),
            $payment(2, 5, 2, null),
            // Segundo pago activo del mismo viaje (otro chofer): no duplica el id.
            $payment(3, 5, 2, null),
            // Pagada y luego revertida: pendiente de pago.
            $payment(4, 5, 3, '2026-12-02 10:00:00'),
            // Pago activo pero de otra empresa: no cuenta para la 5.
            $payment(5, 6, 4, null),
        ]);

        $readModel = new CodeIgniterOperationalTripDashboardReadModel($this->database);

        self::assertSame([1, 2], $readModel->paidSettlementTripIds(5, [1, 2, 3, 4]));
        self::assertSame([2, 1], $readModel->paidSettlementTripIds(5, [2, 1]));
        self::assertSame([], $readModel->paidSettlementTripIds(5, [3, 4]));
        self::assertSame([4], $readModel->paidSettlementTripIds(6, [4]));
        self::assertSame([], $readModel->paidSettlementTripIds(5, []));
    }

    public function testFilterOptionsListOnlyWhatAppearsInTripsOfTheScope(): void
    {
        $readModel = new CodeIgniterOperationalTripDashboardReadModel($this->database);

        $options = $readModel->filterOptions(5, null);
        self::assertSame([
            ['id' => 7, 'label' => 'AA111AA · T01'],
            ['id' => 8, 'label' => 'BB222BB · T02'],
        ], $options['equipment']);
        self::assertSame([
            ['id' => 4, 'label' => 'Agro Norte'],
            ['id' => 3, 'label' => 'Cliente Sur'],
        ], $options['customers']);
        self::assertSame([['id' => 11, 'label' => 'Juan Pérez']], $options['drivers']);

        // Brasil sólo tiene el viaje 3: sin asignaciones y con Cliente Sur.
        $brazil = $readModel->filterOptions(5, [20]);
        self::assertSame([], $brazil['equipment']);
        self::assertSame([['id' => 3, 'label' => 'Cliente Sur']], $brazil['customers']);
        self::assertSame([], $brazil['drivers']);

        self::assertSame(['equipment' => [], 'customers' => [], 'drivers' => []], $readModel->filterOptions(5, []));
        self::assertSame(['equipment' => [], 'customers' => [], 'drivers' => []], $readModel->filterOptions(6, null));
    }
}
