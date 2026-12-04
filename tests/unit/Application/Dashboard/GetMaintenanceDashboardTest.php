<?php

declare(strict_types=1);

use App\Application\Dashboard\GetMaintenanceDashboard;
use App\Application\Dashboard\Port\DashboardDuePlans;
use App\Application\Dashboard\Port\DashboardFinancialSummary;
use App\Application\Dashboard\Port\DashboardLatestReadings;
use App\Application\Dashboard\Port\DashboardOverview;
use App\Application\Dashboard\Port\DashboardClock;
use App\Application\Dashboard\Port\DashboardOpenOrderStates;
use App\Application\Identity\ActorContext;
use App\Domain\PreventiveMaintenance\CriterioPlan;
use App\Domain\PreventiveMaintenance\EstadoPlan;
use App\Domain\PreventiveMaintenance\EvaluacionPlan;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use PHPUnit\Framework\TestCase;

final class GetMaintenanceDashboardTest extends TestCase
{
    public function testBuildsScopedOperationalMetricsAndPrioritizesOverdueMaintenance(): void
    {
        $overview = new DashboardOverviewFake();
        $due = new DashboardDuePlansFake([
            $this->dueResult(10, 100, EstadoPlan::PROXIMO, [CriterioPlan::KILOMETRAJE]),
            $this->dueResult(11, 101, EstadoPlan::VENCIDO, [CriterioPlan::KILOMETRAJE]),
        ]);
        $orderStates = new DashboardOpenOrderStatesFake([
            'EN_PROCESO' => 2,
            'ESPERA_REPUESTOS' => 1,
        ]);
        $result = (new GetMaintenanceDashboard($overview, $due, new DashboardFinancialSummaryFake(), new DashboardClockFake(), $orderStates, new DashboardLatestReadingsFake()))->execute($this->actor([
            'equipos.ver', 'planes.ver', 'ordenes.ver',
        ]));

        self::assertSame(3, $result['metrics']['equipmentTotal']);
        self::assertSame(2, $result['metrics']['equipmentActive']);
        self::assertSame(1, $result['metrics']['equipmentWithReadingControl']);
        self::assertSame(1, $result['metrics']['equipmentWithoutReading']);
        self::assertSame(0, $result['metrics']['equipmentWithStaleReading']);
        self::assertSame(1, $result['metrics']['maintenanceDueSoon']);
        self::assertSame(1, $result['metrics']['maintenanceOverdue']);
        self::assertSame(1, $result['metrics']['openOrders']);
        self::assertSame('VENCIDO', $result['upcomingMaintenance'][0]['status']);
        self::assertSame('Vencido por 200 km', $result['upcomingMaintenance'][0]['remaining']);
        self::assertSame(125000.0, $result['financial']['currentMonthArs']);
        self::assertSame(25.0, $result['financial']['variationPercentage']);
        self::assertSame([
            ['status' => 'AL_DIA', 'label' => 'Al día', 'count' => 0],
            ['status' => 'PROXIMO', 'label' => 'Próximos', 'count' => 1],
            ['status' => 'VENCIDO', 'label' => 'Vencidos', 'count' => 1],
            ['status' => 'SIN_DATOS', 'label' => 'Sin datos', 'count' => 0],
        ], $result['charts']['preventiveByState']);
        self::assertSame([
            ['status' => 'EN_PROCESO', 'label' => 'En proceso', 'count' => 2],
            ['status' => 'ESPERA_REPUESTOS', 'label' => 'En espera de repuestos', 'count' => 1],
        ], $result['charts']['openOrdersByState']);
    }

    public function testDoesNotExposeMaintenanceOrOrdersWithoutTheirPermissions(): void
    {
        $due = new DashboardDuePlansFake([$this->dueResult(10, 100, EstadoPlan::VENCIDO, [CriterioPlan::KILOMETRAJE])]);
        $orderStates = new DashboardOpenOrderStatesFake(['EN_PROCESO' => 1]);
        $result = (new GetMaintenanceDashboard(new DashboardOverviewFake(), $due, new DashboardFinancialSummaryFake(), new DashboardClockFake(), $orderStates, new DashboardLatestReadingsFake()))->execute(
            $this->actor(['equipos.ver']),
        );

        self::assertFalse($due->called);
        self::assertSame(0, $result['metrics']['maintenanceOverdue']);
        self::assertSame(0, $result['metrics']['openOrders']);
        self::assertSame([], $result['upcomingMaintenance']);
        self::assertSame([], $result['charts']['preventiveByState']);
        self::assertSame([], $result['charts']['openOrdersByState']);
        self::assertFalse($orderStates->called);
    }

    public function testClassifiesAnOldReadingAsStaleInsteadOfMissing(): void
    {
        $result = (new GetMaintenanceDashboard(
            new DashboardOverviewFake(),
            new DashboardDuePlansFake([]),
            new DashboardFinancialSummaryFake(),
            new DashboardClockFake(),
            new DashboardOpenOrderStatesFake(),
            new DashboardLatestReadingsFake([100 => ['km' => '2026-07-31 00:00:00', 'horas' => null]]),
        ))->execute($this->actor(['equipos.ver', 'lecturas.ver']));

        self::assertSame(0, $result['metrics']['equipmentWithoutReading']);
        self::assertSame(1, $result['metrics']['equipmentWithStaleReading']);
        self::assertSame(1, count($result['readingAttention']));
        self::assertSame('DESACTUALIZADA', $result['readingAttention'][0]['status']);
        self::assertSame('Hace 8 días que no registra km', $result['readingAttention'][0]['detail']);
        self::assertSame(8, $result['readingAttention'][0]['daysSinceReading']);
    }

    public function testIgnoresEquipmentWithoutControlledDimensions(): void
    {
        $result = (new GetMaintenanceDashboard(
            new DashboardOverviewFake(),
            new DashboardDuePlansFake([]),
            new DashboardFinancialSummaryFake(),
            new DashboardClockFake(),
            new DashboardOpenOrderStatesFake(),
            new DashboardLatestReadingsFake(),
        ))->execute($this->actor(['equipos.ver', 'lecturas.ver']));

        self::assertSame(1, $result['metrics']['equipmentWithReadingControl']);
        self::assertSame([100], array_column($result['readingAttention'], 'equipmentId'));
        self::assertSame('Nunca registró km', $result['readingAttention'][0]['detail']);
    }

    public function testAReadingOfAnUncontrolledDimensionDoesNotClearTheAlert(): void
    {
        $overview = new DashboardOverviewFake();
        $result = (new GetMaintenanceDashboard(
            $overview,
            new DashboardDuePlansFake([]),
            new DashboardFinancialSummaryFake(),
            new DashboardClockFake(),
            new DashboardOpenOrderStatesFake(),
            new DashboardLatestReadingsFake([100 => ['km' => null, 'horas' => '2026-08-07 00:00:00']]),
        ))->execute($this->actor(['equipos.ver', 'lecturas.ver']));

        self::assertSame(1, $result['metrics']['equipmentWithoutReading']);
        self::assertSame('Nunca registró km', $result['readingAttention'][0]['detail']);
    }

    public function testReportsMissingPreventiveComplianceDataWhenThereAreNoEvaluablePlans(): void
    {
        $result = (new GetMaintenanceDashboard(
            new DashboardOverviewFake(),
            new DashboardDuePlansFake([]),
            new DashboardFinancialSummaryFake(),
            new DashboardClockFake(),
            new DashboardOpenOrderStatesFake(),
            new DashboardLatestReadingsFake(),
        ))->execute($this->actor(['equipos.ver', 'planes.ver']));

        self::assertNull($result['metrics']['preventiveCompliance']);
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions): ActorContext
    {
        return new ActorContext(7, 5, false, true, ['Administrador'], $permissions, []);
    }

    /** @param list<CriterioPlan> $criteria @return array{plan:PlanMantenimiento,evaluation:EvaluacionPlan} */
    private function dueResult(int $planId, int $equipmentId, EstadoPlan $state, array $criteria): array
    {
        $plan = PlanMantenimiento::reconstituir(
            $planId, 5, $equipmentId, 1,
            1000, null, null,
            100, null, null,
            1000, null, null,
            2000, null, null,
            'MEDIA', true, null,
        );

        return [
            'plan' => $plan,
            'evaluation' => new EvaluacionPlan(
                $state,
                $state === EstadoPlan::VENCIDO ? $criteria : [],
                $state === EstadoPlan::PROXIMO ? $criteria : [],
                [],
            ),
        ];
    }
}

final class DashboardOverviewFake implements DashboardOverview
{
    public function fetch(ActorContext $actor): array
    {
        return [
            'company' => ['id' => 5, 'razon_social' => 'Transportes Demo', 'nombre_fantasia' => 'Transportes Demo'],
            'branches' => [['id' => 9, 'codigo' => 'CENTRAL', 'nombre' => 'Casa Central']],
            'equipments' => [
                ['id' => 100, 'estado' => 'ACTIVO', 'codigo' => 'CAM-100', 'sucursal_id' => 9, 'controla_km' => 1, 'controla_horas' => 0],
                ['id' => 101, 'estado' => 'BAJA', 'codigo' => 'CAM-101', 'sucursal_id' => 9, 'controla_km' => 1, 'controla_horas' => 0],
                ['id' => 102, 'estado' => 'ACTIVO', 'codigo' => 'SEMI-102', 'sucursal_id' => 9, 'controla_km' => 0, 'controla_horas' => 0],
            ],
            'orders' => [
                ['id' => 1, 'estado' => 'EN_PROCESO'],
                ['id' => 2, 'estado' => 'FINALIZADA'],
            ],
            'plans' => [
                ['id' => 10, 'equipo_codigo' => 'SCANIA-R450', 'servicio_nombre' => 'Cambio de aceite', 'sucursal_nombre' => 'Central', 'proximo_km' => 2000, 'km_actual' => 1500, 'proximas_horas' => null, 'horas_actuales' => null, 'proxima_fecha' => null],
                ['id' => 11, 'equipo_codigo' => 'VOLVO-FH', 'servicio_nombre' => 'Servicio mayor', 'sucursal_nombre' => 'Central', 'proximo_km' => 2000, 'km_actual' => 2200, 'proximas_horas' => null, 'horas_actuales' => null, 'proxima_fecha' => null],
            ],
        ];
    }
}

final class DashboardDuePlansFake implements DashboardDuePlans
{
    public bool $called = false;

    public function __construct(private readonly array $results)
    {
    }

    public function fetch(ActorContext $actor, int $companyId): array
    {
        $this->called = true;

        return $this->results;
    }
}

final class DashboardClockFake implements DashboardClock
{
    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-08-08');
    }
}


final class DashboardFinancialSummaryFake implements DashboardFinancialSummary
{
    public function fetch(ActorContext $actor, \DateTimeImmutable $today): array
    {
        return [
            'period' => '2026-08',
            'periodLabel' => 'Ago 2026',
            'currentMonthArs' => 125000.0,
            'previousMonthArs' => 100000.0,
            'variationPercentage' => 25.0,
            'preventiveArs' => 75000.0,
            'correctiveArs' => 50000.0,
            'averagePerEquipmentArs' => 62500.0,
            'equipmentWithCost' => 2,
            'missingExchangeRateCount' => 0,
            'history' => [],
            'topEquipment' => [],
        ];
    }
}

final class DashboardOpenOrderStatesFake implements DashboardOpenOrderStates
{
    public bool $called = false;

    /** @param array<string,int> $states */
    public function __construct(private readonly array $states = [])
    {
    }

    public function fetch(ActorContext $actor): array
    {
        $this->called = true;

        return $this->states;
    }
}

final class DashboardLatestReadingsFake implements DashboardLatestReadings
{
    public bool $called = false;

    /** @param array<int,array{km:?string,horas:?string}> $latest */
    public function __construct(private readonly array $latest = [])
    {
    }

    public function byEquipment(ActorContext $actor): array
    {
        $this->called = true;

        return $this->latest;
    }
}
