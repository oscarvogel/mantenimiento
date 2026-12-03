<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\ClosedTripResultFilters;
use App\Application\Trips\GetClosedTripResults;
use App\Application\Trips\Port\ClosedTripResultReadModel;
use PHPUnit\Framework\TestCase;

final class GetClosedTripResultsTest extends TestCase
{
    private const PERMISSIONS = ['viajes.ver', 'viajes.economico.ver'];

    public function testComputesThePeriodResultOnlyOverTripsWithData(): void
    {
        $fake = $this->fake();
        $fake->rows = [
            $this->trip(),
            $this->trip([
                'id' => 2,
                'numero' => 8,
                'fecha_regreso' => '2026-12-02 12:00:00',
                'km_salida' => 2000,
                'km_regreso' => 2400,
                'legs' => [[
                    'cliente_id' => 2,
                    'cliente' => 'Cliente B',
                    'origen' => 'Rosario',
                    'destino' => 'Mendoza',
                    'toneladas' => null,
                    'flete_facturacion_ars' => null,
                    'flete_liquidacion_ars' => 500.0,
                ]],
                'fuel_ars' => 10.0,
                'fuel_liters' => 5.0,
                'expenses_ars' => 5.0,
                'other_earnings' => [],
            ]),
        ];

        $payload = (new GetClosedTripResults($fake))->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );

        $summary = $payload['summary'];
        self::assertSame(2, $summary['trips']);
        self::assertSame(1, $summary['trips_with_result']);
        self::assertSame(1, $summary['trips_without_result']);
        self::assertSame(1000.0, $summary['revenue']);
        self::assertSame(250.0, $summary['operating_cost']);
        self::assertSame(750.0, $summary['margin']);
        self::assertSame(75.0, $summary['margin_pct']);
        self::assertSame(500, $summary['km']);
        self::assertSame(50.0, $summary['liters']);
        self::assertSame(10.0, $summary['liters_per_100']);
        self::assertSame(2.0, $summary['revenue_per_km']);
        self::assertSame(0.5, $summary['cost_per_km']);
        self::assertSame(0.2, $summary['fuel_per_km']);
        self::assertSame(1.5, $summary['margin_per_km']);
        self::assertSame(5.0, $summary['cost_per_liter']);
        self::assertSame(30.0, $summary['tonnage']);

        self::assertSame('COMPLETO', $payload['trips'][0]['quality']);
        self::assertTrue($payload['trips'][0]['has_result']);
        self::assertSame('SIN_FACTURACION', $payload['trips'][1]['quality']);
        self::assertFalse($payload['trips'][1]['has_result']);
        self::assertSame(1, $payload['quality']['without_result']);

        self::assertSame('2026-12', $payload['monthly'][0]['key']);
        self::assertSame(2, $payload['monthly'][0]['trips']);
        self::assertSame(1, $payload['monthly'][0]['trips_with_result']);
        self::assertSame(1000.0, $payload['monthly'][0]['revenue']);
        self::assertSame(750.0, $payload['monthly'][0]['margin']);
        self::assertSame('Central', $payload['branches'][0]['label']);
    }

    public function testMultiDriverLeavesTheMarginWithoutData(): void
    {
        $fake = $this->fake();
        $row = $this->trip();
        $row['drivers'][] = [
            'empleado_id' => 4,
            'label' => 'Otro Chofer',
            'porcentaje_liquidacion' => 10.0,
            'master_percentage' => null,
        ];
        $fake->rows = [$row];

        $payload = (new GetClosedTripResults($fake))->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );

        self::assertSame('MULTIPLES_CHOFERES', $payload['trips'][0]['quality']);
        self::assertFalse($payload['trips'][0]['has_result']);
        self::assertNull($payload['summary']['margin']);
        self::assertSame(0, $payload['summary']['trips_with_result']);
    }

    public function testFuelWithoutPriceIsAWarningButKeepsTheMargin(): void
    {
        $fake = $this->fake();
        $row = $this->trip();
        $row['fuel_without_price'] = 2;
        $fake->rows = [$row];

        $payload = (new GetClosedTripResults($fake))->execute(
            $this->actor(),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );

        self::assertSame('COMBUSTIBLE_SIN_PRECIO', $payload['trips'][0]['quality']);
        self::assertTrue($payload['trips'][0]['has_result']);
        self::assertContains('combustible_sin_precio', $payload['trips'][0]['alerts']);
        self::assertSame(1, $payload['summary']['fuel_without_price_trips']);
        self::assertSame(750.0, $payload['summary']['margin']);
    }

    public function testRequiresTheEconomicPermission(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');

        (new GetClosedTripResults($this->fake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );
    }

    public function testEmptyBranchScopeReturnsAnEmptyPeriod(): void
    {
        $payload = (new GetClosedTripResults($this->fake()))->execute(
            new ActorContext(1, 5, false, false, [], self::PERMISSIONS, []),
            new ClosedTripResultFilters('2026-12-01', '2026-12-31'),
        );

        self::assertSame(0, $payload['summary']['trips']);
        self::assertSame([], $payload['trips']);
        self::assertSame([], $payload['options']['branches']);
    }

    public function testFiltersDefaultToTheCurrentMonth(): void
    {
        $filters = ClosedTripResultFilters::fromQuery([], new DateTimeImmutable('2026-12-03'));

        self::assertSame('2026-12-01', $filters->from);
        self::assertSame('2026-12-03', $filters->to);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]);
    }

    private function fake(): ClosedTripResultFake
    {
        return new ClosedTripResultFake();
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
}

final class ClosedTripResultFake implements ClosedTripResultReadModel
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
