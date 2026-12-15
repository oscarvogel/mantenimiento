<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GenerateOperationalTripSummaryPdf;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\GetTripCompanyResult;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\OperationalTripOperatorView;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Application\Trips\Port\OperationalTripSummaryPdfRenderer;
use PHPUnit\Framework\TestCase;

/**
 * La pantalla del viaje se usa para liquidar con el chofer: no muestra el
 * margen ni los costos de la empresa. Ese resultado vive en «Resultado para la
 * empresa», detrás de `viajes.economico.ver` (decisión del cliente, 02/12/2026).
 *
 * Ejemplo: facturación 1.000.000, liquidación 800.000 al 14 % (comisión
 * 112.000), combustible 200.000 en el tramo y gastos 50.000 sin tramo.
 * Margen del tramo 688.000; margen del viaje 638.000.
 */
final class GetTripCompanyResultTest extends TestCase
{
    private const ECONOMICS = ['viajes.ver', 'viajes.economico.ver'];

    public function testCompanyResultCarriesInvoiceCostsAndMargin(): void
    {
        $result = $this->companyResult();

        self::assertSame(1_000_000.0, $result['totals']['invoice_ars']);
        self::assertSame(112_000.0, $result['totals']['commission_ars']);
        self::assertSame(362_000.0, $result['totals']['operating_cost_ars']);
        self::assertSame(50_000.0, $result['totals']['unassigned_costs_ars']);
        self::assertSame(638_000.0, $result['totals']['margin_ars']);
        self::assertSame(63.8, $result['totals']['margin_pct']);
        self::assertSame(688_000.0, $result['legs'][0]['margin_ars']);
        self::assertSame(200_000.0, $result['legs'][0]['assigned_costs_ars']);
        self::assertSame(1_000, $result['kpis']['km']);
        self::assertSame(638.0, $result['kpis']['margin_per_km']);
        self::assertFalse($result['draft']);
        self::assertSame(base_url('viajes/operativos/55'), $result['links']['back']);
        self::assertSame(base_url('viajes/operativos/55/resumen.pdf'), $result['links']['summaryPdf']);
    }

    public function testCompanyResultExposesOriginalCurrencyAndArsEquivalentWithScope(): void
    {
        $trip = $this->trip();
        $trip['legs'][0] = array_replace($trip['legs'][0], [
            'moneda' => 'BRL',
            'cotizacion' => 290.0,
            'flete_facturacion' => 4_970.0,
            'flete_facturacion_ars' => 1_441_300.0,
            'moneda_liquidacion' => 'USD',
            'cotizacion_liquidacion' => 1_250.0,
            'flete_liquidacion' => 640.0,
            'flete_liquidacion_ars' => 800_000.0,
        ]);
        $readModel = new CompanyResultReadModelFake($trip);
        $result = (new GetTripCompanyResult(new GetOperationalTrip($readModel)))
            ->execute($this->actor(), 55);

        $leg = $result['legs'][0];
        self::assertSame([5, [10], 55], $readModel->query);
        self::assertSame('BRL', $leg['moneda']);
        self::assertSame(290.0, $leg['cotizacion']);
        self::assertSame(4_970.0, $leg['flete_facturacion']);
        self::assertSame(1_441_300.0, $leg['flete_facturacion_ars']);
        self::assertSame('USD', $leg['moneda_liquidacion']);
        self::assertSame(1_250.0, $leg['cotizacion_liquidacion']);
        self::assertSame(640.0, $leg['flete_liquidacion']);
        self::assertSame(800_000.0, $leg['flete_liquidacion_ars']);
    }

    public function testCompanyResultDoesNotCarryDriverCashOrInternalNotes(): void
    {
        $json = json_encode($this->companyResult(), JSON_THROW_ON_ERROR);

        foreach (['cashMovements', 'otherEarnings', 'observaciones', 'Nota interna', 'csrf'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $json, $forbidden . ' no es parte del resultado de la empresa.');
        }
    }

    public function testTripInProgressIsADraft(): void
    {
        $result = $this->companyResult(['estado' => 'EN_CURSO']);

        self::assertTrue($result['draft']);
        self::assertNotNull($result['links']['summaryPdf']);
    }

    public function testPlannedTripHasNoSummaryPdf(): void
    {
        self::assertNull($this->companyResult(['estado' => 'PLANIFICADO'])['links']['summaryPdf']);
    }

    public function testCancelledTripHasNoCompanyResult(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anulado');

        $this->companyResult(['estado' => 'CANCELADO']);
    }

    public function testRequiresTheEconomicsPermission(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('resultado del viaje para la empresa');

        $this->useCase()->execute($this->actor(['viajes.ver', 'viajes.operar', 'viajes.liquidacion_chofer.ver']), 55);
    }

    public function testRequiresTripReadPermissionToo(): void
    {
        $this->expectException(DomainException::class);

        $this->useCase()->execute($this->actor(['viajes.economico.ver']), 55);
    }

    public function testSuperAdminWithoutCompanyIsRejected(): void
    {
        $this->expectException(DomainException::class);

        $this->useCase()->execute(new ActorContext(1, null, true, true, [], self::ECONOMICS, []), 55);
    }

    public function testQueriesWithinCompanyAndBranchScope(): void
    {
        $readModel = new CompanyResultReadModelFake(null);
        try {
            (new GetTripCompanyResult(new GetOperationalTrip($readModel)))->execute($this->actor(), 55);
            self::fail('Un viaje fuera de alcance no existe para el actor.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no existe o no está autorizado', $exception->getMessage());
        }
        self::assertSame([5, [10], 55], $readModel->query);
    }

    public function testTripScreenOffersTheCompanyResultOnlyWithTheEconomicsPermission(): void
    {
        $withEconomics = (new GetOperationalTrip(new CompanyResultReadModelFake($this->trip())))->execute($this->actor(), 55);
        $operator = (new GetOperationalTrip(new CompanyResultReadModelFake($this->trip())))
            ->execute($this->actor(['viajes.ver', 'viajes.operar', 'viajes.liquidacion_chofer.ver']), 55);
        $cancelled = (new GetOperationalTrip(new CompanyResultReadModelFake($this->trip(['estado' => 'CANCELADO']))))->execute($this->actor(), 55);

        self::assertTrue($withEconomics['canViewCompanyResult']);
        self::assertSame(base_url('viajes/operativos/55/resultado-empresa'), $withEconomics['links']['companyResult']);
        self::assertFalse($operator['canViewCompanyResult']);
        self::assertFalse($cancelled['canViewCompanyResult']);
    }

    public function testTripScreenDropsMarginAndCompanyCosts(): void
    {
        $detail = (new GetOperationalTrip(new CompanyResultReadModelFake($this->trip())))->execute($this->actor(), 55);
        $screen = OperationalTripOperatorView::fromDetail($detail);

        foreach (OperationalTripOperatorView::COMPANY_TOTALS as $key) {
            self::assertArrayNotHasKey($key, $screen['totals'], $key . ' no se muestra en la pantalla del viaje.');
        }
        foreach (OperationalTripOperatorView::COMPANY_LEG_FIELDS as $key) {
            self::assertArrayNotHasKey($key, $screen['legs'][0], $key . ' no se muestra en el tramo.');
        }
        self::assertArrayNotHasKey('summaryPdf', $screen['links'], 'El resumen PDF es interno.');
        self::assertStringNotContainsString('638000', json_encode($screen, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('688000', json_encode($screen, JSON_THROW_ON_ERROR));
    }

    public function testTripScreenKeepsWhatIsLoadedFromIt(): void
    {
        $detail = (new GetOperationalTrip(new CompanyResultReadModelFake($this->trip())))->execute($this->actor(), 55);
        $screen = OperationalTripOperatorView::fromDetail($detail);

        // El flete de facturación se carga en el tramo y el importe de cada
        // carga de combustible se sigue viendo (decisión del cliente).
        self::assertSame(1_000_000.0, $screen['legs'][0]['flete_facturacion_ars']);
        self::assertSame(200_000.0, $screen['fuel'][0]['importe_ars']);
        self::assertSame(200_000.0, $screen['totals']['fuel_amount_ars']);
        self::assertSame(112_000.0, $screen['totals']['commission_ars']);
        self::assertNotNull($screen['settlement']);
        self::assertTrue($screen['legs'][0]['tiene_cargas']);
    }

    public function testLegWithFuelWithoutPriceStillCountsAsHavingCharges(): void
    {
        $trip = $this->trip();
        $trip['fuel'] = [['importe_ars' => null, 'litros' => 300.0, 'kilometraje' => null, 'tramo_id' => 1]];
        $trip['expenses'] = [];
        $detail = (new GetOperationalTrip(new CompanyResultReadModelFake($trip)))->execute($this->actor(), 55);

        self::assertTrue(OperationalTripOperatorView::fromDetail($detail)['legs'][0]['tiene_cargas']);
    }

    public function testSummaryPdfRequiresTheEconomicsPermission(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('resumen económico');

        (new GenerateOperationalTripSummaryPdf(
            new GetOperationalTrip(new CompanyResultReadModelFake($this->trip())),
            new class implements OperationalTripSummaryPdfRenderer {
                public function render(array $trip): string
                {
                    return '%PDF-fake';
                }
            },
        ))->execute($this->actor(['viajes.ver', 'viajes.operar']), 55);
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions = self::ECONOMICS): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], $permissions, [10]);
    }

    private function useCase(?array $trip = null): GetTripCompanyResult
    {
        return new GetTripCompanyResult(
            new GetOperationalTrip(new CompanyResultReadModelFake($trip ?? $this->trip())),
            static fn (): string => '2026-12-02',
        );
    }

    /** @param array<string,mixed> $tripOverrides @return array<string,mixed> */
    private function companyResult(array $tripOverrides = []): array
    {
        return $this->useCase($this->trip($tripOverrides))->execute($this->actor(), 55);
    }

    /** @param array<string,mixed> $tripOverrides @return array<string,mixed> */
    private function trip(array $tripOverrides = []): array
    {
        return [
            'trip' => array_replace([
                'id' => 55, 'numero' => 42, 'estado' => 'FINALIZADO', 'estado_label' => 'Finalizado', 'sucursal' => 'Argentina',
                'fecha_salida_real' => '2026-11-01', 'fecha_regreso_real' => '2026-11-05',
                'km_salida' => 100_000, 'km_regreso' => 101_000, 'observaciones' => 'Nota interna',
            ], $tripOverrides),
            'assignments' => [
                ['rol' => 'TRACTOR', 'label' => 'AA111AA · T01'],
                ['rol' => 'CHOFER', 'empleado_id' => 9, 'porcentaje_liquidacion' => 14.0, 'label' => 'Pérez, Juan'],
            ],
            'legs' => [[
                'id' => 1, 'orden' => 1, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'cliente' => 'Cliente Sur',
                'km' => 1000, 'toneladas' => 30.0,
                'moneda' => 'ARS', 'cotizacion' => 1.0, 'flete_facturacion' => 1_000_000.0, 'flete_facturacion_ars' => 1_000_000.0,
                'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1.0, 'flete_liquidacion' => 800_000.0, 'flete_liquidacion_ars' => 800_000.0,
                'modo_liquidacion' => 'MONTO_ACORDADO', 'observaciones' => 'Nota interna',
            ]],
            'fuel' => [['importe_ars' => 200_000.0, 'litros' => 300.0, 'kilometraje' => null, 'tramo_id' => 1]],
            'expenses' => [['fecha' => '2026-11-02', 'importe' => 50_000.0, 'moneda' => 'ARS', 'importe_ars' => 50_000.0, 'pagado_por' => 'EMPRESA', 'categoria' => 'Gomería', 'tramo_id' => null]],
            'cashMovements' => [['fecha' => '2026-11-01', 'tipo' => 'ANTICIPO', 'importe' => 100_000.0, 'moneda' => 'ARS', 'importe_ars' => 100_000.0]],
            'otherEarnings' => [],
        ];
    }
}

final class CompanyResultReadModelFake implements OperationalTripReadModel
{
    public array $query = [];

    /** @param array<string,mixed>|null $detail */
    public function __construct(private ?array $detail)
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

        return $this->detail;
    }

    public function equipmentOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function driverOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }
}
