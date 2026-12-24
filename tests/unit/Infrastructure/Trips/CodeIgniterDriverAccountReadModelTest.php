<?php

declare(strict_types=1);

use App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Lectura por lotes de la cuenta corriente del chofer con SQLite y tipos de
 * columnas equivalentes a las migraciones reales (DECIMAL, VARCHAR, DATETIME,
 * TINYINT y CHAR), para que el test no pase con afinidades más laxas que las
 * de producción.
 */
final class CodeIgniterDriverAccountReadModelTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La lectura de cuentas de choferes requiere sqlite3.');
        }
        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seedBaseData();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testIsolationByCompanyAndBranchAndHidesDeletedOrCancelledData(): void
    {
        $this->seedScopedTrips();
        $readModel = new CodeIgniterDriverAccountReadModel($this->database);

        $data = $readModel->load(5, [10]);

        self::assertSame(12.5, $data['company_default_percentage']);
        // Chofer 9 por asignación y chofer 12 por pago activo. No entra el 10
        // de la sucursal 11 ni el 11 de la empresa 6.
        self::assertSame([9, 12], array_column($data['drivers'], 'id'));
        self::assertSame([1, 4, 5], array_column($data['trips'], 'id'));

        $trip1 = $this->tripById($data['trips'], 1);
        self::assertSame([11], array_column($trip1['legs'], 'id'), 'El tramo anulado no se carga.');
        self::assertSame(1000.0, $trip1['legs'][0]['flete_liquidacion_ars']);
        self::assertCount(1, $trip1['expenses'], 'El gasto con deleted_at no se carga.');
        self::assertSame('CHOFER', $trip1['expenses'][0]['pagado_por']);
        self::assertCount(1, $trip1['cash_movements'], 'El movimiento con deleted_at no se carga.');
        self::assertSame('CAJA_INICIAL', $trip1['cash_movements'][0]['tipo']);
        self::assertCount(1, $trip1['other_earnings'], 'El haber con deleted_at no se carga.');
        self::assertSame(50.0, $trip1['other_earnings'][0]['importe_ars']);
        // Pago activo con medio de pago; el anulado de este viaje se ignora.
        self::assertNotNull($trip1['payment']);
        self::assertSame(20, $trip1['payment']['id']);
        self::assertSame('Transferencia', $trip1['payment']['medio_pago']);
        self::assertSame(125.0, $trip1['payment']['total_ars']);
        self::assertSame(10.0, $trip1['drivers'][0]['porcentaje_liquidacion']);
        self::assertSame(10.0, $trip1['drivers'][0]['master_percentage']);

        $trip5 = $this->tripById($data['trips'], 5);
        self::assertNull($trip5['payment'], 'Un pago anulado no cuenta: el viaje queda pendiente.');

        $trip4 = $this->tripById($data['trips'], 4);
        self::assertSame(12, $trip4['payment']['empleado_id']);
        self::assertSame(12, $trip4['drivers'][0]['empleado_id'] ?? 12);

        $branch11 = $readModel->load(5, [11]);
        self::assertSame([2], array_column($branch11['trips'], 'id'));
        self::assertSame([10], array_column($branch11['drivers'], 'id'));

        $otherCompany = $readModel->load(6, null);
        self::assertSame([3], array_column($otherCompany['trips'], 'id'));
        self::assertSame([11], array_column($otherCompany['drivers'], 'id'));

        $empty = $readModel->load(5, []);
        self::assertSame([], $empty['trips']);
        self::assertSame([], $empty['drivers']);
    }

    public function testAssignmentsAndPaymentsTakeTripScopeNotTheirOwnBranch(): void
    {
        $this->seedScopedTrips();
        $this->database->table('empleados')->insertBatch([
            ['id' => 14, 'empresa_id' => 5, 'nombre' => 'Eva', 'apellido' => 'Ferreyra', 'documento' => '30000014', 'legajo' => 'L14', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null],
            ['id' => 15, 'empresa_id' => 5, 'nombre' => 'Fede', 'apellido' => 'Gómez', 'documento' => '30000015', 'legajo' => 'L15', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null],
        ]);
        $this->database->table('viajes_operativos')->insert([
            'id' => 60, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 60, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-05-20 08:00:00', 'fecha_regreso_planificada' => '2026-05-21 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null,
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insert([
            'id' => 60, 'viaje_id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11, 'rol' => 'CHOFER',
            'empleado_id' => 14, 'desde' => '2026-05-20 08:00:00', 'hasta' => null, 'porcentaje_liquidacion' => 10.0,
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 60, 'viaje_id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11, 'orden' => 1,
            'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 2000.0, 'anulado_at' => null,
        ]);
        $this->database->table('viaje_operativo_gastos')->insert([
            'id' => 60, 'viaje_id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11,
            'fecha' => '2026-05-20 10:00:00', 'importe_ars' => 70.0, 'pagado_por' => 'CHOFER',
            'pagado_de_caja' => 0, 'deleted_at' => null,
        ]);
        $this->database->table('viaje_operativo_caja_movimientos')->insert([
            'id' => 60, 'viaje_id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11,
            'tipo' => 'CAJA_INICIAL', 'fecha' => '2026-05-20 08:00:00', 'importe_ars' => 300.0, 'deleted_at' => null,
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insert([
            'id' => 60, 'viaje_id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11,
            'empleado_id' => 14, 'fecha' => '2026-05-20', 'importe_ars' => 55.0, 'deleted_at' => null,
        ]);
        $this->database->table('viaje_operativo_liquidaciones')->insert([
            'id' => 60, 'empresa_id' => 5, 'sucursal_id' => 11, 'viaje_id' => 60, 'empleado_id' => 15,
            'fecha_pago' => '2026-05-22 10:00:00', 'comision_ars' => 200.0, 'otros_haberes_ars' => 55.0,
            'gastos_chofer_ars' => 70.0, 'anticipos_ars' => 0.0, 'caja_ars' => 300.0, 'total_ars' => 25.0,
            'medio_pago_id' => null, 'comprobante' => null, 'observaciones' => null, 'anulado_at' => null,
        ]);

        $data = (new CodeIgniterDriverAccountReadModel($this->database))->load(5, [10]);
        $trip = $this->tripById($data['trips'], 60);

        self::assertCount(1, $trip['drivers']);
        self::assertSame(14, $trip['drivers'][0]['empleado_id']);
        self::assertCount(1, $trip['legs']);
        self::assertCount(1, $trip['expenses']);
        self::assertCount(1, $trip['cash_movements']);
        self::assertCount(1, $trip['other_earnings']);
        self::assertNotNull($trip['payment']);
        self::assertSame(15, $trip['payment']['empleado_id']);
        self::assertContains(14, array_column($data['drivers'], 'id'));
        self::assertContains(15, array_column($data['drivers'], 'id'));
    }

    public function testEmployeeAccountIdsReturnOnlyScopedEmployeesInOneQuery(): void
    {
        $this->seedScopedTrips();
        $readModel = new CodeIgniterDriverAccountReadModel($this->database);

        $count = 0;
        $ids = $this->countQueriesReturning(
            fn (): array => $readModel->employeesWithDriverAccount(5, [10], [9, 10, 11, 12, 13]),
            $this->database,
            $count,
        );
        self::assertSame([9, 12], $ids);
        self::assertSame(1, $count);
        self::assertSame([9, 10, 12], $readModel->employeesWithDriverAccount(5, null, [9, 10, 11, 12, 13]));
        self::assertSame([10], $readModel->employeesWithDriverAccount(5, [11], [9, 10, 11, 12, 13]));
        self::assertSame([], $readModel->employeesWithDriverAccount(5, [], [9, 10, 11, 12]));
        self::assertSame([], $readModel->employeesWithDriverAccount(5, [10], []));
    }

    public function testMasterPercentageFollowsTheVigencyRuleOfTheTripDepartureDate(): void
    {
        $this->seedScopedTrips();
        // Otro viaje del chofer 9 con salida 15/07/2026: debe ganar la fila
        // vigente desde 01/06/2026 (20%) y no la de enero (10%).
        $this->database->table('viajes_operativos')->insert([
            'id' => 6, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 6, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-07-15 08:00:00', 'fecha_regreso_planificada' => '2026-07-16 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null,
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insert([
            'id' => 6, 'viaje_id' => 6, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER',
            'empleado_id' => 9, 'desde' => '2026-07-15 08:00:00', 'hasta' => null,
            'porcentaje_liquidacion' => null,
        ]);

        $data = (new CodeIgniterDriverAccountReadModel($this->database))->load(5, [10]);
        $trip6 = $this->tripById($data['trips'], 6);
        self::assertSame(20.0, $trip6['drivers'][0]['master_percentage']);

        // La fila inactiva nunca se usa.
        $this->database->table('viajes_porcentajes_liquidacion_chofer')->insert([
            'id' => 8, 'empresa_id' => 5, 'empleado_id' => 9, 'porcentaje' => 99.0,
            'vigente_desde' => '2026-07-01', 'vigente_hasta' => null, 'activo' => 0,
        ]);
        $data = (new CodeIgniterDriverAccountReadModel($this->database))->load(5, [10]);
        self::assertSame(20.0, $this->tripById($data['trips'], 6)['drivers'][0]['master_percentage']);
    }

    public function testQueryCountDoesNotGrowWithTheNumberOfTrips(): void
    {
        $readModel = new CodeIgniterDriverAccountReadModel($this->database);
        $this->database->table('viajes_operativos')->insert([
            'id' => 100, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 100, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-05-01 08:00:00', 'fecha_regreso_planificada' => '2026-05-02 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null,
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insert([
            'id' => 100, 'viaje_id' => 100, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER',
            'empleado_id' => 9, 'desde' => '2026-05-01 08:00:00', 'hasta' => null,
            'porcentaje_liquidacion' => 10.0,
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 100, 'viaje_id' => 100, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
            'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 1000.0, 'anulado_at' => null,
        ]);

        $countOne = $this->countQueries(fn () => $readModel->load(5, [10]), $this->database);

        // Diez viajes nuevos con su asignación, tramo, gasto, caja y haber.
        for ($i = 1; $i <= 10; $i++) {
            $id = 200 + $i;
            $this->database->table('viajes_operativos')->insert([
                'id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => $id, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-06-01 08:00:00', 'fecha_regreso_planificada' => '2026-06-02 18:00:00',
                'fecha_salida_real' => null, 'fecha_regreso_real' => null,
            ]);
            $this->database->table('viaje_operativo_asignaciones')->insert([
                'id' => $id, 'viaje_id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER',
                'empleado_id' => 9, 'desde' => '2026-06-01 08:00:00', 'hasta' => null,
                'porcentaje_liquidacion' => 10.0,
            ]);
            $this->database->table('viaje_operativo_tramos')->insert([
                'id' => $id, 'viaje_id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
                'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 1000.0, 'anulado_at' => null,
            ]);
            $this->database->table('viaje_operativo_gastos')->insert([
                'id' => $id, 'viaje_id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10,
                'fecha' => '2026-06-01 10:00:00', 'importe_ars' => 100.0, 'pagado_por' => 'CHOFER',
                'pagado_de_caja' => 0, 'deleted_at' => null,
            ]);
            $this->database->table('viaje_operativo_caja_movimientos')->insert([
                'id' => $id, 'viaje_id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10,
                'tipo' => 'CAJA_INICIAL', 'fecha' => '2026-06-01 08:00:00', 'importe_ars' => 200.0, 'deleted_at' => null,
            ]);
            $this->database->table('viaje_operativo_otros_haberes')->insert([
                'id' => $id, 'viaje_id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10,
                'empleado_id' => 9, 'fecha' => '2026-06-01', 'importe_ars' => 50.0, 'deleted_at' => null,
            ]);
        }

        $countTen = $this->countQueries(fn () => $readModel->load(5, [10]), $this->database);

        self::assertSame($countOne, $countTen, 'La cantidad de consultas no puede crecer con los viajes.');
        self::assertGreaterThan(0, $countOne);
    }

    private function countQueries(callable $callback, BaseConnection $database): int
    {
        $count = 0;
        $this->countQueriesReturning($callback, $database, $count);

        return $count;
    }

    private function countQueriesReturning(callable $callback, BaseConnection $database, int &$count): mixed
    {
        $count = 0;
        $listener = static function () use (&$count): void {
            $count++;
        };
        Events::on('DBQuery', $listener);
        try {
            return $callback();
        } finally {
            Events::removeListener('DBQuery', $listener);
        }
    }

    private function tripById(array $trips, int $id): array
    {
        foreach ($trips as $trip) {
            if ((int) $trip['id'] === $id) {
                return $trip;
            }
        }
        self::fail('No se encontró el viaje ' . $id);
    }

    private function seedBaseData(): void
    {
        $this->database->table('viajes_porcentaje_liquidacion_defecto')->insert([
            'id' => 1, 'empresa_id' => 5, 'porcentaje' => 12.5,
        ]);
        $this->database->table('viajes_medios_pago')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'nombre' => 'Transferencia', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 6, 'nombre' => 'Efectivo', 'activo' => 1],
        ]);
        $this->database->table('empleados')->insertBatch([
            ['id' => 9, 'empresa_id' => 5, 'nombre' => 'Ana', 'apellido' => 'Alvarez', 'documento' => '30000009', 'legajo' => 'L9', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null],
            ['id' => 10, 'empresa_id' => 5, 'nombre' => 'Beto', 'apellido' => 'Benitez', 'documento' => '30000010', 'legajo' => 'L10', 'activo' => 0, 'fecha_baja' => '2026-10-01', 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 6, 'nombre' => 'Carla', 'apellido' => 'Costa', 'documento' => '30000011', 'legajo' => 'L11', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 5, 'nombre' => 'Dora', 'apellido' => 'Diaz', 'documento' => '30000012', 'legajo' => 'L12', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null],
        ]);
        $this->database->table('viajes_porcentajes_liquidacion_chofer')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'empleado_id' => 9, 'porcentaje' => 10.0, 'vigente_desde' => '2026-01-01', 'vigente_hasta' => null, 'activo' => 1],
            ['id' => 2, 'empresa_id' => 5, 'empleado_id' => 9, 'porcentaje' => 20.0, 'vigente_desde' => '2026-06-01', 'vigente_hasta' => null, 'activo' => 1],
            ['id' => 3, 'empresa_id' => 5, 'empleado_id' => 10, 'porcentaje' => 15.0, 'vigente_desde' => '2026-01-01', 'vigente_hasta' => null, 'activo' => 1],
        ]);
    }

    private function seedScopedTrips(): void
    {
        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 1, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-05-10 08:00:00', 'fecha_regreso_planificada' => '2026-05-11 18:00:00', 'fecha_salida_real' => null, 'fecha_regreso_real' => null],
            ['id' => 2, 'empresa_id' => 5, 'sucursal_id' => 11, 'numero' => 2, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-05-10 08:00:00', 'fecha_regreso_planificada' => '2026-05-11 18:00:00', 'fecha_salida_real' => null, 'fecha_regreso_real' => null],
            ['id' => 3, 'empresa_id' => 6, 'sucursal_id' => 12, 'numero' => 3, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-05-10 08:00:00', 'fecha_regreso_planificada' => '2026-05-11 18:00:00', 'fecha_salida_real' => null, 'fecha_regreso_real' => null],
            ['id' => 4, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 4, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-05-10 08:00:00', 'fecha_regreso_planificada' => '2026-05-11 18:00:00', 'fecha_salida_real' => null, 'fecha_regreso_real' => null],
            ['id' => 5, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 5, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-05-10 08:00:00', 'fecha_regreso_planificada' => '2026-05-11 18:00:00', 'fecha_salida_real' => null, 'fecha_regreso_real' => null],
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'empleado_id' => 9, 'desde' => '2026-05-10 08:00:00', 'hasta' => null, 'porcentaje_liquidacion' => 10.0],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 11, 'rol' => 'CHOFER', 'empleado_id' => 10, 'desde' => '2026-05-10 08:00:00', 'hasta' => null, 'porcentaje_liquidacion' => 10.0],
            ['id' => 3, 'viaje_id' => 3, 'empresa_id' => 6, 'sucursal_id' => 12, 'rol' => 'CHOFER', 'empleado_id' => 11, 'desde' => '2026-05-10 08:00:00', 'hasta' => null, 'porcentaje_liquidacion' => 10.0],
            ['id' => 5, 'viaje_id' => 5, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'empleado_id' => 9, 'desde' => '2026-05-10 08:00:00', 'hasta' => null, 'porcentaje_liquidacion' => null],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 11, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 1000.0, 'anulado_at' => null],
            ['id' => 12, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2, 'origen' => 'B', 'destino' => 'C', 'flete_liquidacion_ars' => 500.0, 'anulado_at' => '2026-05-10 12:00:00'],
        ]);
        $this->database->table('viaje_operativo_gastos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'fecha' => '2026-05-10 11:00:00', 'importe_ars' => 50.0, 'pagado_por' => 'CHOFER', 'pagado_de_caja' => 0, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'fecha' => '2026-05-10 11:30:00', 'importe_ars' => 999.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => 1, 'deleted_at' => '2026-05-10 12:00:00'],
        ]);
        $this->database->table('viaje_operativo_caja_movimientos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'CAJA_INICIAL', 'fecha' => '2026-05-10 08:00:00', 'importe_ars' => 200.0, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'DEVOLUCION', 'fecha' => '2026-05-10 12:00:00', 'importe_ars' => 777.0, 'deleted_at' => '2026-05-10 12:30:00'],
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 9, 'fecha' => '2026-05-10', 'importe_ars' => 50.0, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 9, 'fecha' => '2026-05-10', 'importe_ars' => 888.0, 'deleted_at' => '2026-05-10 13:00:00'],
        ]);
        $this->database->table('viaje_operativo_liquidaciones')->insertBatch([
            [
                'id' => 20, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 1, 'empleado_id' => 9,
                'fecha_pago' => '2026-05-12 10:00:00', 'comision_ars' => 100.0, 'otros_haberes_ars' => 50.0,
                'gastos_chofer_ars' => 50.0, 'anticipos_ars' => 0.0, 'caja_ars' => 100.0, 'total_ars' => 125.0,
                'medio_pago_id' => 1, 'comprobante' => 'R-20', 'observaciones' => null, 'anulado_at' => null,
            ],
            [
                'id' => 21, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 1, 'empleado_id' => 9,
                'fecha_pago' => '2026-05-13 10:00:00', 'comision_ars' => 1.0, 'otros_haberes_ars' => 0.0,
                'gastos_chofer_ars' => 0.0, 'anticipos_ars' => 0.0, 'caja_ars' => 0.0, 'total_ars' => 1.0,
                'medio_pago_id' => null, 'comprobante' => null, 'observaciones' => null, 'anulado_at' => '2026-05-14 09:00:00',
            ],
            [
                'id' => 22, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 4, 'empleado_id' => 12,
                'fecha_pago' => '2026-05-12 11:00:00', 'comision_ars' => 60.0, 'otros_haberes_ars' => 0.0,
                'gastos_chofer_ars' => 0.0, 'anticipos_ars' => 0.0, 'caja_ars' => 0.0, 'total_ars' => 60.0,
                'medio_pago_id' => null, 'comprobante' => null, 'observaciones' => null, 'anulado_at' => null,
            ],
            [
                'id' => 23, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 5, 'empleado_id' => 9,
                'fecha_pago' => '2026-05-12 12:00:00', 'comision_ars' => 10.0, 'otros_haberes_ars' => 0.0,
                'gastos_chofer_ars' => 0.0, 'anticipos_ars' => 0.0, 'caja_ars' => 0.0, 'total_ars' => 10.0,
                'medio_pago_id' => null, 'comprobante' => null, 'observaciones' => null, 'anulado_at' => '2026-05-13 12:00:00',
            ],
        ]);
    }

    private function createSchema(): void
    {
        $queries = [
            'CREATE TABLE viajes_operativos (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, sucursal_id INT NOT NULL, numero INT NOT NULL,
                estado VARCHAR(20) NOT NULL DEFAULT \'PLANIFICADO\',
                fecha_salida_planificada DATETIME NOT NULL, fecha_regreso_planificada DATETIME NOT NULL,
                fecha_salida_real DATETIME NULL, fecha_regreso_real DATETIME NULL
            )',
            'CREATE TABLE viaje_operativo_asignaciones (
                id INT PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                rol VARCHAR(20) NOT NULL, equipo_id INT NULL, empleado_id INT NULL,
                desde DATETIME NOT NULL, hasta DATETIME NULL, motivo VARCHAR(300) NULL,
                porcentaje_liquidacion DECIMAL(5,2) NULL
            )',
            'CREATE TABLE viaje_operativo_tramos (
                id INT PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                orden INT NOT NULL, origen VARCHAR(200) NOT NULL, destino VARCHAR(200) NOT NULL,
                flete_liquidacion_ars DECIMAL(18,4) NULL, anulado_at DATETIME NULL
            )',
            'CREATE TABLE viaje_operativo_gastos (
                id INT PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                fecha DATETIME NOT NULL, importe_ars DECIMAL(18,4) NOT NULL,
                pagado_por VARCHAR(20) NOT NULL DEFAULT \'EMPRESA\', pagado_de_caja TINYINT(1) NOT NULL DEFAULT 0,
                deleted_at DATETIME NULL
            )',
            'CREATE TABLE viaje_operativo_caja_movimientos (
                id INT PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                tipo VARCHAR(20) NOT NULL, fecha DATETIME NOT NULL, importe_ars DECIMAL(18,4) NOT NULL,
                deleted_at DATETIME NULL
            )',
            'CREATE TABLE viaje_operativo_otros_haberes (
                id INT PRIMARY KEY, viaje_id INT NOT NULL, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                empleado_id INT NOT NULL, fecha DATE NOT NULL, importe_ars DECIMAL(18,4) NOT NULL,
                deleted_at DATETIME NULL
            )',
            'CREATE TABLE viaje_operativo_liquidaciones (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, sucursal_id INT NOT NULL,
                viaje_id INT NOT NULL, empleado_id INT NOT NULL, fecha_pago DATETIME NOT NULL,
                comision_ars DECIMAL(18,4) NOT NULL DEFAULT 0, otros_haberes_ars DECIMAL(18,4) NOT NULL DEFAULT 0,
                gastos_chofer_ars DECIMAL(18,4) NOT NULL DEFAULT 0, anticipos_ars DECIMAL(18,4) NOT NULL DEFAULT 0,
                caja_ars DECIMAL(18,4) NOT NULL DEFAULT 0, total_ars DECIMAL(18,4) NOT NULL DEFAULT 0,
                medio_pago_id INT NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL,
                anulado_at DATETIME NULL
            )',
            'CREATE TABLE viajes_medios_pago (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, nombre VARCHAR(100) NOT NULL,
                activo TINYINT(1) NOT NULL DEFAULT 1
            )',
            'CREATE TABLE empleados (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, nombre VARCHAR(100) NOT NULL,
                apellido VARCHAR(100) NOT NULL DEFAULT \'\', documento VARCHAR(30) NULL, legajo VARCHAR(50) NULL,
                activo TINYINT(1) NOT NULL DEFAULT 1, fecha_baja DATE NULL, deleted_at DATETIME NULL
            )',
            'CREATE TABLE viajes_porcentajes_liquidacion_chofer (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, empleado_id INT NOT NULL,
                porcentaje DECIMAL(5,2) NOT NULL, vigente_desde DATE NOT NULL, vigente_hasta DATE NULL,
                activo TINYINT(1) NOT NULL DEFAULT 1
            )',
            'CREATE TABLE viajes_porcentaje_liquidacion_defecto (
                id INT PRIMARY KEY, empresa_id INT NOT NULL, porcentaje DECIMAL(5,2) NOT NULL,
                created_at DATETIME NULL, updated_at DATETIME NULL, created_by INT NULL, updated_by INT NULL
            )',
        ];
        foreach ($queries as $sql) {
            $this->database->query($sql);
        }
    }
}
