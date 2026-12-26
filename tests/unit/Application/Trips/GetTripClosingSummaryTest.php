<?php

declare(strict_types=1);

use App\Application\CustomerAccounts\Port\ExchangeRateCatalog;
use App\Application\Facturacion\Port\TramoFacturableReader;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\GetTripClosingSummary;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Application\Trips\Port\TripClosingAccountState;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryTramoFacturableReader;

final class GetTripClosingSummaryTest extends TestCase
{
    private const PERMS = ['viajes.ver', 'viajes.operar', 'viajes.liquidar', 'facturacion.emitir', 'clientes.cc.ver', 'clientes.cc.formalizar'];

    public function testProyectaFacturacionCuentaCorrienteYLiquidacionSinResultadoDeLaEmpresa(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());
        $accountState = new TripClosingSummaryAccountStateFake([
            1 => array_replace($this->accountRow(1), ['comprobante' => $this->comprobante()]),
        ]);
        $facturables = new InMemoryTramoFacturableReader();
        $facturables->registrar($this->tramoFacturable(1, true));

        $summary = $this->summary($readModel, $accountState, new TripClosingSummaryRateFake(), $facturables)->execute(
            new ActorContext(1, 5, false, false, [], self::PERMS, [10]),
            55,
        );

        self::assertSame([5, [10], 55], $readModel->query);
        self::assertSame([5, [10], 55], $accountState->query);

        self::assertSame(42, $summary['trip']['numero']);
        self::assertSame('FINALIZADO', $summary['trip']['estado']);
        self::assertSame('AA111AAA · T01', $summary['trip']['tractor']);
        self::assertSame(['AC222AA'], $summary['trip']['acoplados']);
        self::assertSame(['Pérez, Juan'], $summary['trip']['choferes']);

        // Facturar es de la empresa: ni siquiera quien puede emitir recibe el estado acá.
        self::assertNull($summary['facturacion']);
        self::assertArrayNotHasKey('billingCreate', $summary['links']);
        self::assertArrayNotHasKey('billingBase', $summary['links']);

        $leg = $summary['legs'][0];
        self::assertSame(1, $leg['id']);
        self::assertSame('Grupo Pluma', $leg['cliente']);
        self::assertFalse($leg['falta_fecha_fin']);
        self::assertTrue($leg['cuenta_corriente']['puede_formalizar']);
        self::assertSame('PENDIENTE', $leg['cuenta_corriente']['estado_comercial']);
        // 605000 × 300000 / 500000 = 363000 (parte proporcional del total de la factura).
        self::assertSame(363000.0, $leg['cuenta_corriente']['comprobante']['importe_sugerido']);
        // El margen y los costos de la empresa no viajan al panel.
        self::assertArrayNotHasKey('margin_ars', $leg);
        self::assertArrayNotHasKey('assigned_costs_ars', $leg);

        $cuenta = $summary['cuentaCorriente'];
        self::assertTrue($cuenta['visible']);
        self::assertTrue($cuenta['canFormalize']);
        self::assertTrue($cuenta['canOperateTrips']);
        self::assertNotEmpty($cuenta['modalities']);
        self::assertContains('FACTURA_A', $cuenta['invoiceTypes']);
        self::assertSame(['ARS', 'USD'], $cuenta['currencies']);
        self::assertSame(['USD' => 1578.0], $cuenta['currentRates']);

        self::assertTrue($summary['settlement']['available']);
        self::assertSame('Pérez, Juan', $summary['settlement']['driver']);
        self::assertSame(112000.0, $summary['settlement']['total_ars']);
        self::assertFalse($summary['settlement']['paid']);
        self::assertTrue($summary['settlement']['canMarkSettlementPaid']);
        self::assertSame([['id' => 3, 'label' => 'Transferencia']], $summary['options']['paymentMethods']);

        self::assertSame(base_url('viajes/operativos/55/liquidacion/pagar'), $summary['links']['markSettlementPaid']);
        self::assertSame(base_url('viajes/cierre-comercial/tramos/'), $summary['links']['legsBase']);
        self::assertSame(base_url('viajes/operativos/55/tramos/'), $summary['links']['operationalLegsBase']);
        self::assertTrue($summary['canCompleteLegEndDate']);
        self::assertArrayNotHasKey('totals', $summary);
        self::assertArrayNotHasKey('fuel', $summary);
        self::assertArrayNotHasKey('expenses', $summary);
    }

    public function testLaFacturacionNoViajaAlPanelYSoloLaEmpresaRecibeElAvisoConSuEnlace(): void
    {
        $facturables = new InMemoryTramoFacturableReader();
        $facturables->registrar($this->tramoFacturable(1, true));
        $run = fn (array $permissions): array => $this->summary(new TripClosingSummaryReadModelFake($this->detail()), new TripClosingSummaryAccountStateFake([]), null, $facturables)
            ->execute(new ActorContext(1, 5, false, false, [], $permissions, [10]), 55);

        $sin = $run(['viajes.ver', 'viajes.liquidar', 'facturacion.emitir']);
        self::assertNull($sin['facturacion']);
        self::assertNull($sin['links']['companyResult']);

        $con = $run(['viajes.ver', 'viajes.economico.ver', 'facturacion.emitir']);
        self::assertSame(['estado' => 'sin_facturar'], $con['facturacion']);
        self::assertSame(base_url('viajes/operativos/55/resultado-empresa'), $con['links']['companyResult']);

        foreach ([$sin, $con] as $summary) {
            foreach (['flete_facturacion', 'flete_facturacion_ars', 'moneda', 'cotizacion', 'facturacion', 'puede_facturar', 'motivo_bloqueo', 'cliente_facturacion_id'] as $key) {
                self::assertArrayNotHasKey($key, $summary['legs'][0]);
            }
        }
    }

    public function testMarcaElTramoSinFechaDeFin(): void
    {
        $detail = $this->detail();
        $detail['legs'][0]['fecha_fin'] = null;
        $summary = $this->summary(new TripClosingSummaryReadModelFake($detail), new TripClosingSummaryAccountStateFake([]), null)
            ->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]), 55);

        self::assertTrue($summary['legs'][0]['falta_fecha_fin']);
    }

    public function testSoloHabilitaCargarLaFechaDeFinEnUnViajeFinalizadoConPermisoDeOperar(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());
        $summary = $this->summary($readModel, new TripClosingSummaryAccountStateFake([]), null)->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            55,
        );
        self::assertFalse($summary['canCompleteLegEndDate']);

        $openDetail = $this->detail([
            'trip' => array_replace($this->detail()['trip'], ['estado' => 'EN_CURSO', 'estado_label' => 'En curso']),
        ]);
        $openSummary = $this->summary(new TripClosingSummaryReadModelFake($openDetail), new TripClosingSummaryAccountStateFake([]), null)->execute(
            new ActorContext(1, 5, false, false, [], self::PERMS, [10]),
            55,
        );
        self::assertFalse($openSummary['canCompleteLegEndDate']);
    }

    public function testSinPermisoDeCuentaCorrienteNoConsultaNiExponeElEstadoComercial(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());
        $accountState = new TripClosingSummaryAccountStateFake([1 => $this->accountRow(1)]);
        $facturables = new InMemoryTramoFacturableReader();
        $facturables->registrar($this->tramoFacturable(1, true));

        $summary = $this->summary($readModel, $accountState, new TripClosingSummaryRateFake(), $facturables)->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]),
            55,
        );

        self::assertNull($accountState->query, 'No debe consultar la cuenta corriente sin permiso.');
        self::assertFalse($summary['cuentaCorriente']['visible']);
        self::assertFalse($summary['cuentaCorriente']['canFormalize']);
        self::assertSame([], $summary['cuentaCorriente']['modalities']);
        self::assertSame([], $summary['cuentaCorriente']['invoiceTypes']);
        self::assertNull($summary['legs'][0]['cuenta_corriente']);
    }

    public function testVerSinFormalizarMuestraElEstadoPeroNoHabilitaFormalizar(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());
        $accountState = new TripClosingSummaryAccountStateFake([1 => $this->accountRow(1)]);
        $facturables = new InMemoryTramoFacturableReader();
        $facturables->registrar($this->tramoFacturable(1, true));

        $summary = $this->summary($readModel, $accountState, new TripClosingSummaryRateFake(), $facturables)->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'clientes.cc.ver'], [10]),
            55,
        );

        self::assertTrue($summary['cuentaCorriente']['visible']);
        self::assertFalse($summary['cuentaCorriente']['canFormalize']);
        self::assertFalse($summary['legs'][0]['cuenta_corriente']['puede_formalizar']);
        self::assertSame([], $summary['cuentaCorriente']['currentRates']);
    }

    public function testTramoFormalizadoNoSeVuelveAOfrecerParaFormalizar(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());
        $formalized = array_replace($this->accountRow(1), [
            'estado_comercial' => 'FORMALIZADO',
            'estado_comercial_label' => 'Formalizado',
            'cargo' => ['id' => 31, 'modalidad' => 'MEMO_AUTORIZADO', 'importe_ars' => 1000000.0],
        ]);
        $accountState = new TripClosingSummaryAccountStateFake([1 => $formalized]);
        $facturables = new InMemoryTramoFacturableReader();
        $facturables->registrar($this->tramoFacturable(1, true));

        $summary = $this->summary($readModel, $accountState, new TripClosingSummaryRateFake(), $facturables)->execute(
            new ActorContext(1, 5, false, false, [], self::PERMS, [10]),
            55,
        );

        self::assertFalse($summary['legs'][0]['cuenta_corriente']['puede_formalizar']);
        self::assertSame(31, $summary['legs'][0]['cuenta_corriente']['cargo']['id']);
    }

    public function testLiquidacionPagadaViajaConSuPagoYElPermisoDeReversion(): void
    {
        $detail = $this->detail([
            'settlement_payment' => [
                'id' => 9,
                'fecha_pago' => '2026-12-03 10:00:00',
                'total_ars' => 112000.0,
                'medio_pago' => 'Transferencia',
                'comprobante' => 'REC-1',
                'pagado_por_nombre' => 'Administración',
            ],
        ]);
        $readModel = new TripClosingSummaryReadModelFake($detail);
        $accountState = new TripClosingSummaryAccountStateFake([1 => $this->accountRow(1)]);
        $facturables = new InMemoryTramoFacturableReader();

        $summary = $this->summary($readModel, $accountState, new TripClosingSummaryRateFake(), $facturables)->execute(
            new ActorContext(1, 5, false, false, [], self::PERMS, [10]),
            55,
        );

        self::assertTrue($summary['settlement']['paid']);
        self::assertSame('REC-1', $summary['settlement']['payment']['comprobante']);
        self::assertFalse($summary['settlement']['canMarkSettlementPaid']);
        self::assertTrue($summary['settlement']['canVoidSettlementPayment']);
    }

    public function testSinPermisoDeViajesRechazaLaConsulta(): void
    {
        $readModel = new TripClosingSummaryReadModelFake($this->detail());

        $this->expectException(DomainException::class);

        $this->summary($readModel, new TripClosingSummaryAccountStateFake([]), null)->execute(
            new ActorContext(1, 5, false, false, [], [], [10]),
            55,
        );
    }

    private function summary(
        OperationalTripReadModel $readModel,
        ?TripClosingAccountState $accountState,
        ?ExchangeRateCatalog $rates,
        ?TramoFacturableReader $facturables = null,
    ): GetTripClosingSummary {
        return new GetTripClosingSummary(
            new GetOperationalTrip($readModel, null, null, $facturables),
            $accountState,
            $rates,
        );
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function detail(array $overrides = []): array
    {
        return array_replace([
            'trip' => [
                'id' => 55,
                'numero' => 42,
                'estado' => 'FINALIZADO',
                'estado_label' => 'Finalizado',
                'sucursal' => 'Argentina',
                'fecha_salida_real' => '2026-11-01 08:00:00',
                'fecha_regreso_real' => '2026-11-03 18:00:00',
            ],
            'assignments' => [
                ['rol' => 'TRACTOR', 'label' => 'AA111AAA · T01'],
                ['rol' => 'ACOPLADO', 'label' => 'AC222AA', 'empleado_id' => null],
                ['rol' => 'CHOFER', 'label' => 'Pérez, Juan', 'empleado_id' => 7, 'porcentaje_liquidacion' => 14.0],
            ],
            'legs' => [[
                'id' => 1,
                'orden' => 1,
                'origen' => 'Umuarama',
                'destino' => 'Santiago',
                'cliente_id' => 4,
                'cliente' => 'Grupo Pluma',
                'moneda' => 'USD',
                'cotizacion' => 1530.0,
                'flete_facturacion' => 2800.0,
                'flete_facturacion_ars' => 1000000.0,
                'flete_liquidacion_ars' => 800000.0,
                'fecha_inicio' => '2026-11-01',
                'fecha_fin' => '2026-11-03',
            ]],
            'fuel' => [],
            'expenses' => [],
            'cashMovements' => [],
            'otherEarnings' => [],
            'settlement_payment' => null,
            'options' => [
                'paymentMethods' => [['id' => 3, 'label' => 'Transferencia']],
            ],
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private function accountRow(int $legId): array
    {
        return [
            'tramo_id' => $legId,
            'viaje_id' => 55,
            'numero' => 42,
            'orden' => 1,
            'origen' => 'Umuarama',
            'destino' => 'Santiago',
            'cliente_id' => 4,
            'cliente' => 'Grupo Pluma',
            'sucursal' => 'Argentina',
            'fecha_regreso_real' => '2026-11-03 18:00:00',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-03',
            'moneda' => 'USD',
            'flete_estimado' => 2800.0,
            'cotizacion_estimada' => 1530.0,
            'flete_estimado_ars' => 4284000.0,
            'estado_comercial' => 'PENDIENTE',
            'estado_comercial_label' => 'Pendiente de formalizar',
            'cargo' => null,
            'comprobante' => null,
            'motivo_no_cobrable' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function comprobante(): array
    {
        return [
            'id' => 71,
            'tipo' => 'FACTURA_A',
            'punto_venta' => 1,
            'numero' => 18,
            'numero_documento' => '0001-00000018',
            'fecha' => '2026-12-23',
            'moneda' => 'ARS',
            'cotizacion' => null,
            'importe_neto_tramo' => 300000.0,
            'importe_neto_total' => 500000.0,
            'importe_total' => 605000.0,
            'importe_proporcional' => true,
        ];
    }

    private function tramoFacturable(int $id, bool $puede): TramoFacturable
    {
        return new TramoFacturable(
            tramoId: $id,
            viajeId: 55,
            viajeNumero: 42,
            viajeEstado: 'FINALIZADO',
            orden: 1,
            origen: 'Umuarama',
            destino: 'Santiago',
            fechaFin: '2026-11-03',
            clienteId: 4,
            clienteNombre: 'Grupo Pluma',
            documento: '30-12345678-9',
            documentoTipo: 1,
            condicionIvaId: 1,
            fleteFacturacionArs: '1000000.0000',
            moneda: 'ARS',
            cotizacion: '1.000000',
            fleteFacturacion: '1000000.0000',
            puedeFacturar: $puede,
            motivoBloqueo: null,
        );
    }
}

final class TripClosingSummaryReadModelFake implements OperationalTripReadModel
{
    public array $query = [];

    /** @param array<string,mixed> $data */
    public function __construct(private array $data)
    {
    }

    public function branches(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function equipmentOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function driverOptions(int $companyId, ?array $branchIds): array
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

        return $this->data;
    }
}

final class TripClosingSummaryAccountStateFake implements TripClosingAccountState
{
    public ?array $query = null;

    /** @param array<int,array<string,mixed>> $legs */
    public function __construct(private array $legs)
    {
    }

    public function legsForTrip(int $companyId, ?array $branchIds, int $tripId): array
    {
        $this->query = [$companyId, $branchIds, $tripId];

        return $this->legs;
    }
}

final class TripClosingSummaryRateFake implements ExchangeRateCatalog
{
    public function currencyExists(string $currency): bool
    {
        return in_array(strtoupper($currency), ['ARS', 'USD'], true);
    }

    public function currentRate(int $companyId, string $currency): ?float
    {
        return strtoupper($currency) === 'USD' ? 1578.0 : null;
    }

    public function currentRateDetail(int $companyId, string $currency): ?array
    {
        return $this->currentRate($companyId, $currency) === null
            ? null
            : ['rate' => 1578.0, 'fecha' => '2026-12-23', 'fuente' => 'CATALOGO_EMPRESA'];
    }

    public function currencies(): array
    {
        return ['ARS', 'USD'];
    }
}
