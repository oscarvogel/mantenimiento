<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Application\Trips\Port\TripOdometerTelemetry;
use PHPUnit\Framework\TestCase;

final class GetOperationalTripTest extends TestCase
{
    public function testLoadsDetailWithinActorScopeAndEnablesActionsForPlannedTrip(): void
    {
        $readModel = new GetOperationalTripReadModelFake('PLANIFICADO');
        $detail = (new GetOperationalTrip($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]),
            55,
        );

        self::assertSame([5, [10], 55], $readModel->query);
        self::assertSame(42, $detail['trip']['numero']);
        self::assertTrue($detail['canStart']);
        self::assertTrue($detail['canCancel']);
        self::assertSame(base_url('viajes/operativos/55'), $detail['links']['detail']);
    }

    public function testStartedTripCanBeClosedOrCancelledButNotStarted(): void
    {
        $readModel = new GetOperationalTripReadModelFake('EN_CURSO');
        $detail = (new GetOperationalTrip($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]),
            55,
        );

        self::assertFalse($detail['canStart']);
        self::assertTrue($detail['canCancel']);
        self::assertTrue($detail['canClose']);
    }

    public function testFinishedTripCannotBeCancelled(): void
    {
        $readModel = new GetOperationalTripReadModelFake('FINALIZADO');
        $detail = (new GetOperationalTrip($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]),
            55,
        );

        self::assertFalse($detail['canCancel']);
    }

    public function testComputesCommissionAndMarginWithAssignedAndUnassignedCosts(): void
    {
        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'porcentaje_liquidacion' => 14.0]],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
            'fuel' => [['importe_ars' => 200_000.0, 'tramo_id' => 1, 'litros' => 300.0, 'kilometraje' => null]],
            'expenses' => [
                ['importe_ars' => 50_000.0, 'tramo_id' => 1, 'pagado_de_caja' => false],
                ['importe_ars' => 10_000.0, 'tramo_id' => null, 'pagado_de_caja' => false],
            ],
        ]);

        self::assertSame(1_000_000.0, $detail['totals']['invoice_ars']);
        self::assertSame(112_000.0, $detail['totals']['commission_ars']);
        self::assertSame(250_000.0, $detail['totals']['assigned_costs_ars']);
        self::assertSame(10_000.0, $detail['totals']['unassigned_costs_ars']);
        self::assertSame(628_000.0, $detail['totals']['margin_ars']);
        self::assertSame(62.8, $detail['totals']['margin_pct']);
        self::assertSame(112_000.0, $detail['legs'][0]['commission_ars']);
        self::assertSame(638_000.0, $detail['legs'][0]['margin_ars']);
    }

    public function testFuelWithoutPriceCountsLitersButNotCost(): void
    {
        $detail = $this->detail([
            'legs' => [[
                'id' => 1, 'orden' => 1, 'origen' => 'Rosario', 'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0,
            ]],
            'fuel' => [
                ['importe_ars' => 200_000.0, 'tramo_id' => 1, 'litros' => 300.0, 'kilometraje' => null],
                ['importe_ars' => null, 'importe' => null, 'tramo_id' => 1, 'litros' => 120.5, 'kilometraje' => null],
            ],
        ]);

        self::assertSame(420.5, $detail['totals']['fuel_liters']);
        self::assertSame(200_000.0, $detail['totals']['fuel_amount_ars']);
        self::assertSame(1, $detail['totals']['fuel_without_price']);
        self::assertSame(120.5, $detail['totals']['fuel_liters_without_price']);
        self::assertSame(200_000.0, $detail['totals']['assigned_costs_ars']);
        self::assertTrue($detail['canCompleteFuelPrices']);
        self::assertStringEndsWith('viajes/operativos/combustible-sin-precio', $detail['links']['fuelPending']);
    }

    public function testChamberFuelCountsAsCostButNotAsConsumption(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 1_000, 'km_regreso' => 2_000],
            'fuel' => [
                ['importe_ars' => 200_000.0, 'tramo_id' => null, 'litros' => 300.0, 'kilometraje' => null, 'destino' => 'TRACTOR'],
                ['importe_ars' => 50_000.0, 'tramo_id' => null, 'litros' => 100.0, 'kilometraje' => null, 'destino' => 'CAMARA_FRIA'],
                ['importe_ars' => 10_000.0, 'tramo_id' => null, 'litros' => 20.0, 'kilometraje' => null, 'destino' => 'UREA'],
            ],
        ]);

        // La cámara fría y la urea suman al costo, no al L/100 km del camión.
        self::assertSame(300.0, $detail['totals']['fuel_liters']);
        self::assertSame(100.0, $detail['totals']['fuel_liters_camara_fria']);
        self::assertSame(20.0, $detail['totals']['fuel_liters_urea']);
        self::assertSame(420.0, $detail['totals']['fuel_liters_total']);
        self::assertSame(260_000.0, $detail['totals']['fuel_amount_ars']);
        self::assertSame(30.0, $detail['consumption']['liters_per_100']);
    }

    public function testUsesMasterPercentageWhenTripAssignmentHasNone(): void
    {
        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'empleado_id' => 7, 'porcentaje_liquidacion' => null, 'master_percentage' => 14.0, 'label' => 'Ana Chofer']],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
        ]);

        self::assertSame(14.0, $detail['totals']['driver_percentage']);
        self::assertSame('MAESTRO', $detail['totals']['driver_percentage_source']);
        self::assertSame(112_000.0, $detail['totals']['commission_ars']);
        self::assertNotNull($detail['settlement']);
    }

    public function testUsesTheCompanyDefaultWhenNeitherTheTripNorTheMasterHasAPercentage(): void
    {
        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'empleado_id' => 7, 'porcentaje_liquidacion' => null, 'master_percentage' => null, 'label' => 'Ana Chofer']],
            'company_default_percentage' => 14.0,
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
        ]);

        self::assertSame(14.0, $detail['totals']['driver_percentage']);
        self::assertSame('EMPRESA', $detail['totals']['driver_percentage_source']);
        self::assertSame(112_000.0, $detail['totals']['commission_ars']);
    }

    public function testWithoutAnySourceThePercentageStaysUndefined(): void
    {
        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'empleado_id' => 7, 'porcentaje_liquidacion' => null, 'master_percentage' => null, 'label' => 'Ana Chofer']],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
        ]);

        self::assertNull($detail['totals']['driver_percentage']);
        self::assertNull($detail['totals']['driver_percentage_source']);
        self::assertNull($detail['totals']['commission_ars']);
    }

    public function testComputesDriverSettlementWithEarningsExpensesAndCash(): void
    {        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'empleado_id' => 7, 'porcentaje_liquidacion' => 14.0, 'label' => 'Ana Chofer']],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
            'fuel' => [['importe_ars' => 200_000.0, 'tramo_id' => 1, 'litros' => 300.0, 'kilometraje' => null]],
            'expenses' => [
                ['importe_ars' => 50_000.0, 'tramo_id' => 1, 'pagado_por' => 'CHOFER'],
                ['importe_ars' => 20_000.0, 'tramo_id' => 1, 'pagado_por' => 'CAJA'],
                ['importe_ars' => 10_000.0, 'tramo_id' => null, 'pagado_por' => 'EMPRESA'],
            ],
            'cashMovements' => [
                ['tipo' => 'ANTICIPO', 'importe_ars' => 100_000.0],
                ['tipo' => 'RETIRO', 'importe_ars' => 30_000.0],
                ['tipo' => 'DEVOLUCION', 'importe_ars' => 5_000.0],
            ],
            'otherEarnings' => [
                ['empleado_id' => 7, 'importe_ars' => 25_000.0],
                ['empleado_id' => 8, 'importe_ars' => 99_000.0],
            ],
        ]);

        self::assertSame(82_000.0, $detail['settlement']['total_ars']);
        self::assertSame(-55_000.0, $detail['settlement']['account_balance_ars']);
        self::assertSame(25_000.0, $detail['settlement']['other_earnings_ars']);
        self::assertSame(50_000.0, $detail['settlement']['driver_expenses_ars']);
        self::assertSame(20_000.0, $detail['settlement']['cash_expenses_ars']);
        self::assertSame(130_000.0, $detail['settlement']['advances_ars']);
        self::assertSame(5_000.0, $detail['settlement']['returns_ars']);
        self::assertSame(25_000.0, $detail['totals']['other_earnings_ars']);
        self::assertSame(583_000.0, $detail['totals']['margin_ars']);
    }

    public function testDoesNotInventSettlementWhenThereAreSeveralDrivers(): void
    {
        $detail = $this->detail([
            'assignments' => [
                ['rol' => 'CHOFER', 'empleado_id' => 7, 'porcentaje_liquidacion' => 14.0],
                ['rol' => 'CHOFER', 'empleado_id' => 8, 'porcentaje_liquidacion' => 10.0],
            ],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
        ]);

        self::assertNull($detail['settlement']);
        self::assertFalse($detail['totals']['settlement_available']);
    }

    public function testDoesNotInventCommissionWhenThereAreSeveralDrivers(): void
    {
        $detail = $this->detail([
            'assignments' => [
                ['rol' => 'CHOFER', 'porcentaje_liquidacion' => 14.0],
                ['rol' => 'CHOFER', 'porcentaje_liquidacion' => 10.0],
            ],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => 1_000_000.0,
                'flete_liquidacion_ars' => 800_000.0,
            ]],
        ]);

        self::assertTrue($detail['totals']['multiple_drivers']);
        self::assertNull($detail['totals']['commission_ars']);
        self::assertNull($detail['totals']['margin_ars']);
        self::assertNull($detail['legs'][0]['commission_ars']);
    }

    public function testShowsNoMarginWithoutLegs(): void
    {
        $detail = $this->detail([]);

        self::assertFalse($detail['totals']['has_legs']);
        self::assertNull($detail['totals']['margin_ars']);
        self::assertSame(0.0, $detail['totals']['invoice_ars']);
    }

    public function testDoesNotInventTotalsWhenLegsStillHaveMissingAmounts(): void
    {
        $detail = $this->detail([
            'assignments' => [['rol' => 'CHOFER', 'porcentaje_liquidacion' => 14.0]],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'flete_facturacion_ars' => null,
                'flete_liquidacion_ars' => null,
            ]],
        ]);

        self::assertNull($detail['totals']['invoice_ars']);
        self::assertNull($detail['totals']['liquidation_ars']);
        self::assertNull($detail['totals']['commission_ars']);
        self::assertNull($detail['totals']['margin_ars']);
        self::assertSame([1], $detail['totals']['legs_without_amounts']);
        self::assertFalse($detail['totals']['invoice_complete']);
        self::assertFalse($detail['totals']['liquidation_complete']);
        self::assertNull($detail['settlement']);
    }

    public function testAvisaQueElRecorridoTerminoYElViajeSigueEnCurso(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
            'assignments' => [['rol' => 'TRACTOR', 'equipo_id' => 7, 'km_actual' => 148_900]],
            'legs' => [
                ['id' => 1, 'orden' => 1, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'fecha_fin' => '2026-11-02', 'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0],
                ['id' => 2, 'orden' => 2, 'origen' => 'Córdoba', 'destino' => 'Rosario', 'fecha_fin' => '2026-11-11', 'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0],
            ],
        ]);

        self::assertTrue($detail['recorrido_cerrado']);
        self::assertTrue($detail['cierre_pendiente']);
        self::assertSame('2026-11-11', $detail['fecha_cierre_sugerida']);
        self::assertSame(148_900, $detail['km_cierre_sugerido']);
    }

    public function testSugiereElOdometroDeRegresoDeLaTelemetriaHastaElFinDelRecorrido(): void
    {
        $telemetry = new GetOperationalTripTelemetryFake(['km' => 148_650, 'observed_at' => '2026-11-11 22:40:00', 'provider' => 'AUTOTRAC']);
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
            'assignments' => [['rol' => 'TRACTOR', 'equipo_id' => 7, 'km_actual' => 148_900]],
            'legs' => [
                ['id' => 2, 'orden' => 1, 'origen' => 'Córdoba', 'destino' => 'Rosario', 'fecha_fin' => '2026-11-11', 'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0],
            ],
        ], $telemetry);

        self::assertSame(148_650, $detail['km_cierre_sugerido'], 'La telemetría del día de regreso gana a la última lectura del equipo');
        self::assertSame('TELEMETRIA', $detail['km_cierre_sugerencia']['source']);
        self::assertSame('AUTOTRAC', $detail['km_cierre_sugerencia']['provider']);
        self::assertSame('2026-11-11 19:40:00', $detail['km_cierre_sugerencia']['observed_at'], 'Se muestra en hora local');
        // Fin del 11/11 en Buenos Aires (UTC-3) = 12/11 02:59:59 UTC.
        self::assertSame([5, 7, '2026-11-12 02:59:59'], $telemetry->query);
    }

    public function testSinTelemetriaSugiereLaUltimaLecturaDelEquipo(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
            'assignments' => [['rol' => 'TRACTOR', 'equipo_id' => 7, 'km_actual' => 148_900]],
            'legs' => [],
        ], new GetOperationalTripTelemetryFake(null));

        self::assertSame(148_900, $detail['km_cierre_sugerido']);
        self::assertSame('EQUIPO', $detail['km_cierre_sugerencia']['source']);
    }

    public function testUnaFallaDeTelemetriaNoImpideAbrirElViaje(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
            'assignments' => [['rol' => 'TRACTOR', 'equipo_id' => 7, 'km_actual' => 148_900]],
        ], new GetOperationalTripTelemetryFake(null, true));

        self::assertSame(148_900, $detail['km_cierre_sugerido']);
    }

    public function testExponeElRangoTipicoDeConsumoParaAvisarAlCerrar(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
        ]);

        self::assertSame(['min' => 20.0, 'max' => 60.0], $detail['consumption']['typical_range']);
    }

    public function testUnTramoSinCerrarDejaElViajeEnCurso(): void
    {
        $detail = $this->detail([
            'trip' => ['id' => 55, 'numero' => 42, 'estado' => 'EN_CURSO', 'km_salida' => 145_300],
            'assignments' => [['rol' => 'TRACTOR', 'equipo_id' => 7, 'km_actual' => 148_900]],
            'legs' => [
                ['id' => 1, 'orden' => 1, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'fecha_fin' => '2026-11-02', 'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0],
                ['id' => 2, 'orden' => 2, 'origen' => 'Córdoba', 'destino' => 'Rosario', 'fecha_fin' => null, 'flete_facturacion_ars' => 1_000_000.0, 'flete_liquidacion_ars' => 800_000.0],
            ],
        ]);

        self::assertFalse($detail['recorrido_cerrado']);
        self::assertFalse($detail['cierre_pendiente']);
        self::assertNull($detail['fecha_cierre_sugerida']);
    }

    public function testRejectsActorWithoutReadPermission(): void
    {
        $this->expectException(DomainException::class);

        (new GetOperationalTrip(new GetOperationalTripReadModelFake('PLANIFICADO')))->execute(
            new ActorContext(1, 5, false, false, [], [], [10]),
            55,
        );
    }

    public function testTreatsTripOutsideScopeAsNotFound(): void
    {
        $readModel = new GetOperationalTripReadModelFake(null);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no existe');

        (new GetOperationalTrip($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            55,
        );
    }

    /** @param array<string,mixed> $data */
    private function detail(array $data, ?TripOdometerTelemetry $telemetry = null): array
    {
        return (new GetOperationalTrip(new GetOperationalTripReadModelFake('EN_CURSO', $data), $telemetry, 'America/Argentina/Buenos_Aires'))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]),
            55,
        );
    }
}

final class GetOperationalTripReadModelFake implements OperationalTripReadModel
{
    public array $query = [];

    /** @param array<string,mixed> $data */
    public function __construct(private ?string $status, private array $data = [])
    {
    }

    public function branches(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array
    {
        return ['items' => [], 'total' => 0];
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        $this->query = [$companyId, $branchIds, $tripId];
        if ($this->status === null) {
            return null;
        }

        return array_replace([
            'trip' => ['id' => $tripId, 'numero' => 42, 'estado' => $this->status],
            'assignments' => [],
            'stops' => [],
            'legs' => [],
            'fuel' => [],
            'expenses' => [],
            'cashMovements' => [],
            'otherEarnings' => [],
        ], $this->data);
    }
    public function equipmentOptions(int $companyId, ?array $branchIds): array { return []; }
    public function driverOptions(int $companyId, ?array $branchIds): array { return []; }
}

final class GetOperationalTripTelemetryFake implements TripOdometerTelemetry
{
    public array $query = [];

    /** @param array{km:int, observed_at:string, provider:string}|null $reading */
    public function __construct(private ?array $reading, private bool $fails = false)
    {
    }

    public function odometerAt(int $companyId, int $equipmentId, ?string $untilUtc): ?array
    {
        $this->query = [$companyId, $equipmentId, $untilUtc];
        if ($this->fails) {
            throw new RuntimeException('Telemetría caída');
        }

        return $this->reading;
    }
}
