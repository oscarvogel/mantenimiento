<?php

declare(strict_types=1);

use App\Application\Gerencial\GetTripsResultWithMaintenance;
use App\Application\Gerencial\Port\MaintenanceCostReadModel;
use App\Application\Identity\ActorContext;
use App\Application\Trips\ClosedTripResultFilters;
use App\Application\Trips\GetClosedTripResults;
use App\Application\Trips\Port\ClosedTripResultReadModel;
use PHPUnit\Framework\TestCase;

final class GetTripsResultWithMaintenanceTest extends TestCase
{
    private const PERMISSIONS = ['viajes.ver', 'viajes.economico.ver', 'ordenes.ver'];

    public function testSumsMaintenanceByEquipmentWithoutChangingTheTripMargin(): void
    {
        $trips = $this->tripFake([$this->trip()]);
        $maintenance = $this->maintenanceFake([
            $this->order(1, 20, 'AA111AA', 1000, 600, 300, 100),
            $this->order(2, 21, 'BB222BB', 500, 500, 0, 0),
        ]);

        $payload = $this->useCase($trips, $maintenance)->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );

        self::assertSame(750.0, $payload['summary']['margin'], 'El margen de viajes previo no cambia.');
        self::assertSame(1000.0, $payload['summary']['revenue']);
        self::assertSame(1500.0, $payload['summary']['maintenance']['cost']);
        self::assertSame(-750.0, $payload['summary']['margin_after_maintenance']);
        self::assertTrue($payload['summary']['maintenance_applied']);

        $byId = array_column($payload['equipment'], null, 'equipment_id');
        self::assertSame(1000.0, $byId[20]['maintenance']['cost']);
        self::assertSame(-250.0, $byId[20]['margin_after_maintenance']);
        self::assertSame(0, $byId[21]['trips']);
        self::assertFalse($byId[21]['has_trips']);
        self::assertSame(500.0, $byId[21]['maintenance']['cost']);
        self::assertNull($byId[21]['margin_after_maintenance'], 'Un camión sin viajes no produce porcentaje ni margen.');
        self::assertContains(21, array_column($payload['options']['equipment'], 'id'));
    }

    public function testPartsExcludedOnlyRemovesIdentifiableParts(): void
    {
        $payload = $this->useCase(
            $this->tripFake([$this->trip()]),
            $this->maintenanceFake([$this->order(1, 20, 'AA111AA', 1000, 600, 300, 100)]),
        )->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31', includeParts: false),
        );

        self::assertSame(750.0, $payload['summary']['margin']);
        self::assertSame(700.0, $payload['summary']['maintenance']['cost']);
        self::assertSame(50.0, $payload['summary']['margin_after_maintenance']);
        self::assertFalse($payload['summary']['maintenance']['is_partial']);
    }

    public function testMissingAmountIsReportedAndNeverTurnedIntoZero(): void
    {
        $payload = $this->useCase(
            $this->tripFake([$this->trip()]),
            $this->maintenanceFake([$this->order(1, 20, 'AA111AA', 0, 0, 0, 0)]),
        )->execute($this->actor(), new ClosedTripResultFilters('2026-12-01', '2026-12-31'));

        self::assertNull($payload['summary']['maintenance']['cost']);
        self::assertNull($payload['summary']['margin_after_maintenance']);
        self::assertSame(1, $payload['maintenance']['missing_amount_total']);
        self::assertTrue($payload['equipment'][0]['maintenance']['all_without_amount']);
        self::assertStringContainsString('ordenes-sin-monto', (string) $payload['maintenance']['links']['missing_amount']);
    }

    public function testForeignCurrencyWithoutHistoricalArsIsNotSummed(): void
    {
        $payload = $this->useCase(
            $this->tripFake([$this->trip()]),
            $this->maintenanceFake([$this->order(1, 20, 'AA111AA', 100, 0, 0, 100, [
                'moneda_original' => 'BRL',
                'importe_original' => 100,
                'importe_ars' => null,
            ])]),
        )->execute($this->actor(), new ClosedTripResultFilters('2026-12-01', '2026-12-31'));

        self::assertNull($payload['summary']['maintenance']['cost']);
        self::assertSame(1, $payload['maintenance']['missing_conversion_total']);
        self::assertNull($payload['summary']['margin_after_maintenance']);
    }

    public function testCustomerFilterShowsMaintenanceButDoesNotDiscountIt(): void
    {
        $maintenance = $this->maintenanceFake([
            $this->order(1, 20, 'AA111AA', 1000, 600, 300, 100),
            $this->order(2, 21, 'BB222BB', 500, 500, 0, 0),
        ]);
        $payload = $this->useCase($this->tripFake([$this->trip()]), $maintenance)->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31', customerId: 1),
        );

        self::assertSame(750.0, $payload['summary']['margin'], 'El margen filtrado no se toca.');
        self::assertNull($payload['summary']['margin_after_maintenance']);
        self::assertTrue($payload['maintenance']['attribution_blocked']);
        self::assertTrue($payload['summary']['maintenance_informational']);
        self::assertSame([20], $maintenance->lastEquipmentIds, 'Solo se informa el mantenimiento de los equipos filtrados.');
        self::assertSame([20], array_column($payload['equipment'], 'equipment_id'));
    }

    public function testWithoutFiltersAMaintenanceOnlyTruckIsIncluded(): void
    {
        $payload = $this->useCase(
            $this->tripFake([$this->trip()]),
            $this->maintenanceFake([$this->order(2, 21, 'BB222BB', 500, 500, 0, 0)]),
        )->execute($this->actor(), new ClosedTripResultFilters('2026-12-01', '2026-12-31'));

        $byId = array_column($payload['equipment'], null, 'equipment_id');
        self::assertArrayHasKey(21, $byId);
        self::assertSame(1, $payload['maintenance']['maintenance_only_equipment']);
        self::assertSame(250.0, $payload['summary']['margin_after_maintenance']);
    }

    private function useCase(ClosedTripResultReadModel $trips, MaintenanceCostReadModel $maintenance): GetTripsResultWithMaintenance
    {
        return new GetTripsResultWithMaintenance(new GetClosedTripResults($trips), $maintenance);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]);
    }

    private function tripFake(array $rows): MaintenanceTripResultFake
    {
        $fake = new MaintenanceTripResultFake();
        $fake->rows = $rows;

        return $fake;
    }

    private function maintenanceFake(array $rows): MaintenanceCostFake
    {
        $fake = new MaintenanceCostFake();
        $fake->rows = $rows;

        return $fake;
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function trip(array $overrides = []): array
    {
        return $overrides + [
            'id' => 1,
            'numero' => 7,
            'sucursal_id' => 10,
            'sucursal' => 'Central',
            'fecha_salida' => '2026-11-28 08:00:00',
            'fecha_regreso' => '2026-12-01 18:00:00',
            'km_salida' => 1000,
            'km_regreso' => 1500,
            'tractor' => 'AA111AA',
            'tractor_id' => 20,
            'drivers' => [[
                'empleado_id' => 3,
                'label' => 'Juan Pérez',
                'porcentaje_liquidacion' => null,
                'master_percentage' => 10.0,
            ]],
            'company_default_percentage' => null,
            'legs' => [[
                'cliente_id' => 1,
                'cliente' => 'Cliente A',
                'origen' => 'Posadas',
                'destino' => 'Córdoba',
                'toneladas' => 30.0,
                'flete_facturacion_ars' => 1000.0,
                'flete_liquidacion_ars' => 800.0,
            ]],
            'fuel_ars' => 100.0,
            'fuel_liters' => 50.0,
            'fuel_without_price' => 0,
            'expenses_ars' => 50.0,
            'other_earnings' => [['empleado_id' => 3, 'importe_ars' => 20.0]],
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function order(
        int $id,
        int $equipmentId,
        string $label,
        float $total,
        float $labor,
        float $parts,
        float $other,
        array $overrides = [],
    ): array {
        return $overrides + [
            'id' => $id,
            'numero' => 'OT-' . $id,
            'equipo_id' => $equipmentId,
            'equipo_label' => $label,
            'sucursal_id' => 10,
            'fecha_finalizacion' => '2026-12-10 12:00:00',
            'origen' => 'CORRECTIVO',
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

final class MaintenanceTripResultFake implements ClosedTripResultReadModel
{
    /** @var list<array<string,mixed>> */
    public array $rows = [];

    public function trips(int $companyId, ?array $branchIds, ClosedTripResultFilters $filters): array
    {
        return $this->rows;
    }

    public function options(int $companyId, ?array $branchIds): array
    {
        return [
            'branches' => [['id' => 10, 'code' => 'C', 'name' => 'Central']],
            'equipment' => [['id' => 20, 'label' => 'AA111AA', 'hint' => '']],
            'drivers' => [['id' => 3, 'label' => 'Juan Pérez']],
            'customers' => [['id' => 1, 'label' => 'Cliente A']],
        ];
    }
}

final class MaintenanceCostFake implements MaintenanceCostReadModel
{
    /** @var list<array<string,mixed>> */
    public array $rows = [];

    /** @var list<int>|null */
    public ?array $lastEquipmentIds = null;

    public function orders(
        int $companyId,
        ?array $branchIds,
        string $from,
        string $to,
        ?array $equipmentIds = null,
        ?int $branchId = null,
        ?int $equipmentId = null,
    ): array {
        $this->lastEquipmentIds = $equipmentIds;

        return array_values(array_filter($this->rows, static function (array $row) use ($equipmentIds, $branchId, $equipmentId): bool {
            if ($equipmentIds !== null && ! in_array((int) $row['equipo_id'], $equipmentIds, true)) {
                return false;
            }
            if ($branchId !== null && (int) $row['sucursal_id'] !== $branchId) {
                return false;
            }
            if ($equipmentId !== null && (int) $row['equipo_id'] !== $equipmentId) {
                return false;
            }

            return true;
        }));
    }
}
