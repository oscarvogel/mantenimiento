<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetOperationalTripsDashboard;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripDashboardReadModel;
use PHPUnit\Framework\TestCase;

final class GetOperationalTripsDashboardTest extends TestCase
{
    public function testScopesDashboardAndCalculatesIndicatorsFromReliableData(): void
    {
        $readModel = new DashboardReadModelFake();
        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar', 'viajes.economico.ver'], [10, 20]),
            new OperationalTripFilters(from: '2026-10-01', to: '2026-10-31', branchId: 10),
        );

        self::assertSame([5, [10, 20], 10], $readModel->tripsQuery);
        self::assertSame([['id' => 7, 'label' => 'AA111AA · T01']], $payload['options']['equipment']);
        self::assertSame([['id' => 3, 'label' => 'Cliente Sur']], $payload['options']['customers']);
        self::assertSame([['id' => 11, 'label' => 'Juan Pérez']], $payload['options']['drivers']);
        self::assertSame([['id' => 10, 'code' => 'AR', 'name' => 'Argentina'], ['id' => 20, 'code' => 'BR', 'name' => 'Brasil']], $payload['options']['branches']);
        self::assertSame(1, $payload['summary']['en_curso']);
        self::assertSame(1, $payload['summary']['planificados']);
        self::assertSame(1, $payload['summary']['finalizados']);
        self::assertSame(1, $payload['summary']['cancelados']);
        self::assertSame(3, $payload['summary']['total']);
        self::assertSame(2, $payload['summary']['active_total']);
        self::assertSame(600, $payload['summary']['km']);
        self::assertSame(1, $payload['summary']['km_trips']);
        self::assertSame(100.0, $payload['summary']['km_coverage']);
        self::assertSame(400.0, $payload['summary']['liters']);
        self::assertSame(2, $payload['summary']['fuel_trips']);
        self::assertSame(50.0, $payload['summary']['liters_per_100']);
        self::assertSame(400000.0, $payload['summary']['fuel_cost_ars']);
        self::assertSame(150000.0, $payload['summary']['expenses_ars']);
        self::assertSame(1400000.0, $payload['summary']['billing_ars']);
        self::assertSame('2026-10', $payload['monthly'][0]['month']);
        self::assertSame(3, $payload['monthly'][0]['trips']);
        self::assertSame(600, $payload['monthly'][0]['km']);
        self::assertSame([1, 2], array_map(static fn (array $trip): int => $trip['id'], $payload['currentTrips']));
        self::assertSame('AA111AA · T01', $payload['currentTrips'][0]['tractor']);
        self::assertSame(['Juan Pérez'], $payload['currentTrips'][0]['choferes']);
        self::assertSame('Rosario', $payload['currentTrips'][0]['origen']);
        self::assertSame('Córdoba', $payload['currentTrips'][0]['destino']);
        self::assertSame(1, $payload['currentTrips'][0]['tramos']);
        self::assertSame(2, $payload['currentTrips'][0]['paradas']);
        self::assertSame('Argentina', $payload['currentTrips'][0]['sucursal']);
        self::assertSame([], $payload['closedTrips']);
        self::assertSame(0, $payload['closedTripsTotal']);
        self::assertNull($payload['links']['driverTrips']);
        self::assertSame([1, 2], $readModel->detailIds);
        self::assertSame([1, 1, 1, 1], array_map(static fn (array $item): int => $item['value'], $payload['statusBreakdown']));
        self::assertTrue($payload['canOperate']);
        self::assertSame(base_url('viajes/operativos/dashboard'), $payload['links']['index']);
    }

    public function testChamberFuelIsCostButNotTruckConsumption(): void
    {
        $readModel = new DashboardReadModelFake();
        // El viaje finalizado de 600 km cargó 300 L al camión y 100 L a la cámara.
        $readModel->rows[2]['litros'] = 400.0;
        $readModel->rows[2]['litros_tractor'] = 300.0;
        $readModel->rows[2]['litros_camara_fria'] = 100.0;
        $readModel->rows[2]['combustible_ars'] = 400000.0;

        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.economico.ver'], [10]),
            new OperationalTripFilters(from: '2026-10-01', to: '2026-10-31', branchId: 10),
        );

        self::assertSame(400.0, $payload['summary']['liters']);
        self::assertSame(100.0, $payload['summary']['liters_camara_fria']);
        self::assertSame(50.0, $payload['summary']['liters_per_100']);
        // 100.000 del viaje en curso + 400.000 del finalizado: el costo suma el
        // gasoil de la cámara fría, el consumo no.
        self::assertSame(500000.0, $payload['summary']['fuel_cost_ars']);
    }

    public function testHidesEconomicsForRolesWithoutTheEconomicsPermission(): void
    {
        $payload = (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10, 20]),
            new OperationalTripFilters(from: '2026-10-01', to: '2026-10-31', branchId: 10),
        );

        self::assertFalse($payload['canSeeEconomics']);
        self::assertNull($payload['summary']['billing_ars']);
        self::assertNull($payload['summary']['fuel_cost_ars']);
        self::assertNull($payload['summary']['expenses_ars']);
        self::assertNull($payload['monthly'][0]['billing_ars']);
        self::assertSame(1, $payload['summary']['en_curso']);
        self::assertSame(600, $payload['summary']['km']);
    }

    public function testKeepsCurrentTripsEvenWhenThePeriodExcludesTheirDate(): void
    {
        $payload = (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(from: '2026-12-01', to: '2026-12-31'),
        );

        self::assertSame(0, $payload['summary']['total']);
        self::assertSame(0, $payload['summary']['finalizados']);
        self::assertSame(2, $payload['summary']['active_total']);
        self::assertCount(2, $payload['currentTrips']);
    }

    public function testShowsClosedTripsOfTheFilteredDriverWithSettlementStatus(): void
    {
        $readModel = new DashboardReadModelFake();
        $readModel->paidSettlementIds = [3];

        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(driverId: 11),
        );

        self::assertSame([3, 5], array_map(static fn (array $trip): int => $trip['id'], $payload['closedTrips']));
        self::assertSame(2, $payload['closedTripsTotal']);
        self::assertSame('Finalizado', $payload['closedTrips'][0]['estado_label']);
        self::assertSame('2026-10-11 18:00:00', $payload['closedTrips'][0]['fecha_regreso']);
        self::assertTrue($payload['closedTrips'][0]['liquidacion_pagada']);
        self::assertFalse($payload['closedTrips'][1]['liquidacion_pagada']);
        self::assertSame(base_url('viajes/operativos/3'), $payload['closedTrips'][0]['url']);
        self::assertSame(base_url('viajes/operativos') . '?chofer=11', $payload['links']['driverTrips']);
        // Una sola llamada a details() para los viajes en curso y los cerrados.
        self::assertSame([1, 2, 3, 5], $readModel->detailIds);
        self::assertSame([5, [3, 5]], $readModel->paidSettlementQuery);
        // Sin permiso económico el panel se ve igual: no viajan importes.
        self::assertFalse($payload['canSeeEconomics']);
        self::assertArrayNotHasKey('billing_ars', $payload['closedTrips'][0]);
    }

    public function testClosedTripsRespectThePeriodAndTheLinkCarriesIt(): void
    {
        $payload = (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(from: '2026-10-01', to: '2026-10-31', driverId: 11),
        );

        // El viaje 5 salió el 20/09: queda fuera del período.
        self::assertSame([3], array_map(static fn (array $trip): int => $trip['id'], $payload['closedTrips']));
        self::assertSame(1, $payload['closedTripsTotal']);
        self::assertSame(
            base_url('viajes/operativos') . '?chofer=11&desde=2026-10-01&hasta=2026-10-31',
            $payload['links']['driverTrips'],
        );

        $empty = (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(from: '2026-12-01', to: '2026-12-31', driverId: 11),
        );

        self::assertSame([], $empty['closedTrips']);
        self::assertSame(0, $empty['closedTripsTotal']);
    }

    public function testClosedTripsAreLimitedToTheTenMostRecentOnes(): void
    {
        $readModel = new DashboardReadModelFake();
        $readModel->rows = [];
        $readModel->paidSettlementIds = [111];
        for ($id = 100; $id <= 111; $id++) {
            $day = $id - 99;
            $readModel->rows[] = $this->finalizedRow($id, sprintf('2026-01-%02d 08:00:00', $day), sprintf('2026-01-%02d 18:00:00', $day));
        }

        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(driverId: 11),
        );

        self::assertSame(12, $payload['closedTripsTotal']);
        self::assertCount(10, $payload['closedTrips']);
        self::assertSame(
            [111, 110, 109, 108, 107, 106, 105, 104, 103, 102],
            array_map(static fn (array $trip): int => $trip['id'], $payload['closedTrips']),
        );
        self::assertTrue($payload['closedTrips'][0]['liquidacion_pagada']);
        self::assertFalse($payload['closedTrips'][1]['liquidacion_pagada']);
    }

    public function testClosedTripsOrderBreaksTiesByDepartureAndId(): void
    {
        $readModel = new DashboardReadModelFake();
        $readModel->rows = [
            $this->finalizedRow(20, '2026-10-01 08:00:00', '2026-10-10 18:00:00', '2026-09-30 08:00:00'),
            $this->finalizedRow(21, '2026-10-02 08:00:00', '2026-10-10 18:00:00', '2026-09-01 08:00:00'),
            $this->finalizedRow(22, '2026-10-02 08:00:00', '2026-10-10 18:00:00', '2026-10-01 08:00:00'),
            $this->finalizedRow(23, '2026-10-02 08:00:00', '2026-10-10 18:00:00', '2026-10-01 08:00:00'),
            // Un cancelado con el regreso más nuevo no entra al panel.
            array_merge($this->finalizedRow(24, '2026-10-03 08:00:00', '2026-10-12 18:00:00'), ['estado' => 'CANCELADO']),
        ];

        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(driverId: 11),
        );

        self::assertSame(
            [23, 22, 21, 20],
            array_map(static fn (array $trip): int => $trip['id'], $payload['closedTrips']),
        );
        self::assertSame(4, $payload['closedTripsTotal']);
    }

    /** @return array<string,mixed> */
    private function finalizedRow(int $id, ?string $salidaReal, ?string $regresoReal, ?string $salidaPlanificada = null): array
    {
        return [
            'id' => $id, 'numero' => $id, 'estado' => 'FINALIZADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => $salidaPlanificada ?? $salidaReal,
            'fecha_regreso_planificada' => $regresoReal,
            'fecha_salida_real' => $salidaReal, 'fecha_regreso_real' => $regresoReal,
            'km_salida' => 1000, 'km_regreso' => 1600, 'litros' => 100.0,
            'combustible_ars' => 100000.0, 'gastos_ars' => 0.0, 'flete_facturacion_ars' => 500000.0,
        ];
    }

    public function testDoesNotInventConsumptionWithoutReliableKilometres(): void
    {
        $readModel = new DashboardReadModelFake();
        $readModel->rows = [[
            'id' => 9, 'numero' => 90, 'estado' => 'FINALIZADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-10-10 08:00:00', 'fecha_regreso_planificada' => '2026-10-11 18:00:00',
            'fecha_salida_real' => '2026-10-10 08:00:00', 'fecha_regreso_real' => '2026-10-11 18:00:00',
            'km_salida' => null, 'km_regreso' => null, 'litros' => 300.0,
            'combustible_ars' => 300000.0, 'gastos_ars' => 0.0, 'flete_facturacion_ars' => 500000.0,
        ]];

        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new OperationalTripFilters(),
        );

        self::assertNull($payload['summary']['liters_per_100']);
        self::assertSame(0, $payload['summary']['km']);
    }

    public function testReturnsEmptyPayloadWhenActorHasNoBranches(): void
    {
        $readModel = new DashboardReadModelFake();
        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], []),
            new OperationalTripFilters(),
        );

        self::assertSame([], $payload['currentTrips']);
        self::assertSame([], $payload['monthly']);
        self::assertSame(0, $payload['summary']['total']);
        self::assertSame([], $readModel->tripsQuery);
    }

    public function testRejectsActorWithoutReadPermission(): void
    {
        $this->expectException(DomainException::class);

        (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], [], [10]),
            new OperationalTripFilters(),
        );
    }
}

final class GetOperationalTripsDashboardScopeTest extends TestCase
{
    public function testPassesTruckCustomerAndDriverFiltersToTheReadModel(): void
    {
        $readModel = new DashboardReadModelFake();
        $payload = (new GetOperationalTripsDashboard($readModel))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            OperationalTripFilters::fromQuery(['camion' => '7', 'cliente' => '3', 'chofer' => '11']),
        );

        self::assertSame(7, $readModel->tripsFilters?->equipmentId);
        self::assertSame(3, $readModel->tripsFilters?->customerId);
        self::assertSame(11, $readModel->tripsFilters?->driverId);
        self::assertSame(7, $payload['filters']['equipmentId']);
        self::assertSame(3, $payload['filters']['customerId']);
        self::assertSame(11, $payload['filters']['driverId']);
    }

    public function testWithoutBranchesTheOptionsAreEmpty(): void
    {
        $payload = (new GetOperationalTripsDashboard(new DashboardReadModelFake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], []),
            new OperationalTripFilters(),
        );

        self::assertSame([], $payload['options']['equipment']);
        self::assertSame([], $payload['options']['customers']);
        self::assertSame([], $payload['options']['drivers']);
    }
}

final class DashboardReadModelFake implements OperationalTripDashboardReadModel
{
    public array $tripsQuery = [];

    public ?OperationalTripFilters $tripsFilters = null;

    public function filterOptions(int $companyId, ?array $branchIds): array
    {
        return [
            'equipment' => [['id' => 7, 'label' => 'AA111AA · T01']],
            'customers' => [['id' => 3, 'label' => 'Cliente Sur']],
            'drivers' => [['id' => 11, 'label' => 'Juan Pérez']],
        ];
    }

    public array $detailIds = [];

    /** @var list<array<string,mixed>> */
    public array $rows = [
        [
            'id' => 1, 'numero' => 11, 'estado' => 'EN_CURSO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-10-01 08:00:00', 'fecha_regreso_planificada' => '2026-10-03 18:00:00',
            'fecha_salida_real' => '2026-10-01 08:00:00', 'fecha_regreso_real' => null,
            'km_salida' => 1000, 'km_regreso' => null, 'litros' => 100.0,
            'combustible_ars' => 100000.0, 'gastos_ars' => 50000.0, 'flete_facturacion_ars' => 500000.0,
        ],
        [
            'id' => 2, 'numero' => 12, 'estado' => 'PLANIFICADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-11-05 08:00:00', 'fecha_regreso_planificada' => '2026-11-06 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null,
            'km_salida' => null, 'km_regreso' => null, 'litros' => 0.0,
            'combustible_ars' => 0.0, 'gastos_ars' => 0.0, 'flete_facturacion_ars' => 0.0,
        ],
        [
            'id' => 3, 'numero' => 13, 'estado' => 'FINALIZADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-10-10 08:00:00', 'fecha_regreso_planificada' => '2026-10-11 18:00:00',
            'fecha_salida_real' => '2026-10-10 08:00:00', 'fecha_regreso_real' => '2026-10-11 18:00:00',
            'km_salida' => 1000, 'km_regreso' => 1600, 'litros' => 300.0,
            'combustible_ars' => 300000.0, 'gastos_ars' => 100000.0, 'flete_facturacion_ars' => 900000.0,
        ],
        [
            'id' => 4, 'numero' => 14, 'estado' => 'CANCELADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-10-15 08:00:00', 'fecha_regreso_planificada' => '2026-10-16 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null,
            'km_salida' => null, 'km_regreso' => null, 'litros' => 0.0,
            'combustible_ars' => 0.0, 'gastos_ars' => 0.0, 'flete_facturacion_ars' => 0.0,
        ],
        [
            'id' => 5, 'numero' => 15, 'estado' => 'FINALIZADO', 'sucursal_id' => 10,
            'fecha_salida_planificada' => '2026-09-20 08:00:00', 'fecha_regreso_planificada' => '2026-09-21 18:00:00',
            'fecha_salida_real' => '2026-09-20 08:00:00', 'fecha_regreso_real' => '2026-09-21 18:00:00',
            'km_salida' => 5000, 'km_regreso' => 5400, 'litros' => 100.0,
            'combustible_ars' => 100000.0, 'gastos_ars' => 0.0, 'flete_facturacion_ars' => 200000.0,
        ],
    ];

    public function branches(int $companyId, ?array $branchIds): array
    {
        return [
            ['id' => 10, 'code' => 'AR', 'name' => 'Argentina'],
            ['id' => 20, 'code' => 'BR', 'name' => 'Brasil'],
        ];
    }

    public function trips(int $companyId, ?array $branchIds, OperationalTripFilters $filters): array
    {
        $this->tripsQuery = [$companyId, $branchIds, $filters->branchId];
        $this->tripsFilters = $filters;

        return $this->rows;
    }

    public function details(int $companyId, array $tripIds): array
    {
        $this->detailIds = $tripIds;

        $known = [
            1 => [
                'tractor' => 'AA111AA · T01',
                'choferes' => ['Juan Pérez'],
                'origen' => 'Rosario',
                'destino' => 'Córdoba',
                'paradas' => 2,
                'tramos' => 1,
            ],
            2 => [
                'tractor' => 'AA222AA · T02',
                'choferes' => ['Ana Gómez'],
                'origen' => 'Córdoba',
                'destino' => 'Mendoza',
                'paradas' => 3,
                'tramos' => 2,
            ],
        ];
        $generic = [
            'tractor' => 'AA111AA · T01',
            'choferes' => ['Juan Pérez'],
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'paradas' => 1,
            'tramos' => 1,
        ];

        $details = [];
        foreach ($tripIds as $tripId) {
            $details[(int) $tripId] = $known[(int) $tripId] ?? $generic;
        }

        return $details;
    }

    /** @var list<int> */
    public array $paidSettlementIds = [];

    public array $paidSettlementQuery = [];

    public function paidSettlementTripIds(int $companyId, array $tripIds): array
    {
        $this->paidSettlementQuery = [$companyId, $tripIds];

        return array_values(array_filter(
            $tripIds,
            fn (int $tripId): bool => in_array($tripId, $this->paidSettlementIds, true),
        ));
    }
}
