<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Trips\CorrectTripLeg;
use App\Application\Trips\Port\TripLegFormalizedChargeLookup;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Domain\Trips\TripSettlementPayment;
use App\Infrastructure\Trips\CodeIgniterOperationalTripRepository;
use App\Infrastructure\Trips\CodeIgniterTripDirectoryLookup;
use App\Infrastructure\Trips\CodeIgniterTripLegRepository;
use App\Infrastructure\Trips\CodeIgniterTripLocalityLookup;
use App\Infrastructure\Trips\CodeIgniterTripsUnitOfWork;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;

final class OperationalTripLegCorrectionHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const INVOICE_ROUTE = 'viajes/operativos/55/tramos/9/flete-facturacion';

    private \CodeIgniter\Database\BaseConnection $database;
    private InMemoryEstadoFacturacionDeViaje $estados;
    private CorrectionHttpSettlementPayments $payments;
    private CorrectionHttpFormalizedCharges $charges;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');

        $this->buildSchema();
        $this->estados = new InMemoryEstadoFacturacionDeViaje();
        $this->payments = new CorrectionHttpSettlementPayments();
        $this->charges = new CorrectionHttpFormalizedCharges();

        $db = $this->database;
        Services::injectMock('correctTripLeg', new CorrectTripLeg(
            new CodeIgniterOperationalTripRepository($db),
            new CodeIgniterTripLegRepository($db),
            new CodeIgniterTripDirectoryLookup($db),
            new CodeIgniterTripLocalityLookup($db),
            new CodeIgniterTripsUnitOfWork($db),
            $this->estados,
            $this->payments,
            $this->charges,
            null,
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
        ));
        Services::injectMock('setTripLegInvoice', new \App\Application\Trips\SetTripLegInvoice(
            new CodeIgniterOperationalTripRepository($db),
            new CodeIgniterTripLegRepository($db),
            new CodeIgniterTripLegRepository($db),
            new CodeIgniterTripDirectoryLookup($db),
            new CodeIgniterTripsUnitOfWork($db),
            $this->estados,
            $this->charges,
        ));
        Services::injectMock('completeTripLegEndDate', new \App\Application\Trips\CompleteTripLegEndDate(
            new CodeIgniterOperationalTripRepository($db),
            new CodeIgniterTripLegRepository($db),
            new \App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup($db),
            new CodeIgniterTripsUnitOfWork($db),
            $this->estados,
        ));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->dropTables();
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }

        parent::tearDown();
    }

    public function testCorrectionRouteRequiresTripsOperationPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertMatchesRegularExpression(
            "#post\\('viajes/operativos/\\(:num\\)/tramos/\\(:num\\)/corregir',[^\\n]*'OperationalTrips::correctLeg/\\\$1/\\\$2',[^\\n]*'auth', 'permission:viajes\\.operar'#",
            $routes,
        );
    }

    public function testCorrectionWithoutCsrfIsRejectedAndChangesNothing(): void
    {
        try {
            $this->actingAs(12)->post('viajes/operativos/55/tramos/9/corregir', $this->payload());
            self::fail('Sin CSRF la corrección debe rechazarse.');
        } catch (SecurityException) {
        }

        $this->assertLegUnchanged();
    }

    public function testViewerWithoutOperationPermissionCannotCorrect(): void
    {
        $this->actingAs(13)
            ->post('viajes/operativos/55/tramos/9/corregir', $this->form($this->payload()))
            ->assertStatus(403);

        $this->assertLegUnchanged();
    }

    public function testCorrectsAFinalizedLegWithReasonAndAuditsBeforeAfterAndReason(): void
    {
        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload([
                'moneda' => 'BRL',
                'cotizacion' => '290',
                'flete_facturacion' => '4970',
                'moneda_liquidacion' => 'ARS',
                'flete_liquidacion' => '750000',
                'motivo_correccion' => 'Error en el flete del chofer',
            ])),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('corregido', (string) session()->getFlashdata('success'));

        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertEquals(750_000.0, (float) $leg['flete_liquidacion']);
        // El flete de facturación no se toca desde la pantalla del viaje, ni
        // aunque alguien lo agregue al formulario a mano (26/12/2026).
        self::assertSame('ARS', $leg['moneda']);
        self::assertEquals(1.0, (float) $leg['cotizacion']);
        self::assertEquals(1_000_000.0, (float) $leg['flete_facturacion']);
        self::assertEquals(1_000_000.0, (float) $leg['flete_facturacion_ars']);

        $trip = $this->database->table('viajes_operativos')->where('id', 55)->get()->getRowArray();
        self::assertSame('FINALIZADO', $trip['estado']);
        self::assertSame('2026-11-05 00:00:00', $trip['fecha_regreso_planificada']);

        $audit = $this->database->table('viaje_operativo_movimientos_auditoria')->get()->getResultArray();
        self::assertCount(1, $audit);
        self::assertSame('TRAMO', $audit[0]['movimiento_tipo']);
        self::assertSame('CORRECCION', $audit[0]['accion']);
        self::assertSame(9, (int) $audit[0]['movimiento_id']);
        self::assertSame(12, (int) $audit[0]['usuario_id']);
        $before = json_decode((string) $audit[0]['datos_anteriores'], true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $audit[0]['datos_nuevos'], true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(800_000.0, (float) $before['flete_liquidacion']);
        self::assertEquals(750_000.0, (float) $after['flete_liquidacion']);
        self::assertSame('Error en el flete del chofer', $after['motivo_correccion']);
    }

    public function testCorrectingFromTheTripScreenKeepsAForeignInvoice(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update([
            'moneda' => 'USD', 'cotizacion' => 1530, 'flete_facturacion' => 2800, 'flete_facturacion_ars' => 4_284_000,
        ]);
        $payload = $this->payload(['flete_liquidacion' => '750000']);
        unset($payload['moneda'], $payload['cotizacion'], $payload['flete_facturacion']);

        $this->actingAs(12)->post('viajes/operativos/55/tramos/9/corregir', $this->form($payload));

        $leg = $this->leg();
        self::assertSame('USD', $leg['moneda']);
        self::assertEquals(1530.0, (float) $leg['cotizacion']);
        self::assertEquals(2_800.0, (float) $leg['flete_facturacion']);
        self::assertEquals(4_284_000.0, (float) $leg['flete_facturacion_ars']);
        self::assertEquals(750_000.0, (float) $leg['flete_liquidacion']);
    }

    public function testInvoiceRouteIsDeniedToWhoOperatesTripsWithoutEconomics(): void
    {
        foreach ([12, 13] as $userId) {
            $this->actingAs($userId)->post(self::INVOICE_ROUTE, $this->form($this->invoice()))->assertStatus(403);
        }

        $this->assertLegUnchanged();
    }

    public function testInvoiceRouteRequiresCsrf(): void
    {
        try {
            $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->invoice());
            self::fail('Sin CSRF el flete debe rechazarse.');
        } catch (SecurityException) {
        }

        $this->assertLegUnchanged();
    }

    public function testCompanyLoadsTheInvoiceOfAnOpenTripWithoutTouchingTheDriverSide(): void
    {
        $this->database->table('viajes_operativos')->where('id', 55)->update(['estado' => 'EN_CURSO']);
        // Tramo que heredaba la moneda de facturación para liquidar al chofer.
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update([
            'moneda_liquidacion' => null, 'cotizacion_liquidacion' => null,
            'flete_facturacion' => null, 'flete_facturacion_ars' => null,
        ]);

        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice(['motivo_correccion' => ''])))
            ->assertRedirectTo(base_url('viajes/operativos/55/resultado-empresa'));

        $leg = $this->leg();
        self::assertSame('USD', $leg['moneda']);
        self::assertEquals(1530.0, (float) $leg['cotizacion']);
        self::assertEquals(2_800.0, (float) $leg['flete_facturacion']);
        self::assertEquals(4_284_000.0, (float) $leg['flete_facturacion_ars']);
        self::assertSame('ARS', $leg['moneda_liquidacion']);
        self::assertEquals(1.0, (float) $leg['cotizacion_liquidacion']);
        self::assertEquals(800_000.0, (float) $leg['flete_liquidacion']);
        self::assertEquals(800_000.0, (float) $leg['flete_liquidacion_ars']);
        self::assertSame(['EDICION'], array_column($this->audit(), 'accion'));
    }

    public function testAFinalizedTripNeedsAReasonToChangeTheInvoice(): void
    {
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice(['motivo_correccion' => ''])));
        self::assertStringContainsString('motivo', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();

        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertEquals(2_800.0, (float) $this->leg()['flete_facturacion']);
        $audit = $this->audit();
        self::assertSame(['CORRECCION'], array_column($audit, 'accion'));
        self::assertStringContainsString('Flete mal cargado', (string) $audit[0]['datos_nuevos']);
    }

    public function testCompanyLoadsTheMissingInvoiceOfAClosedAndPaidTripWithoutAReason(): void
    {
        $this->withoutInvoice();
        $this->payments->active = ['id' => 7];

        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice(['motivo_correccion' => ''])))
            ->assertRedirectTo(base_url('viajes/operativos/55/resultado-empresa'));

        $leg = $this->leg();
        self::assertEquals(4_284_000.0, (float) $leg['flete_facturacion_ars']);
        self::assertEquals(800_000.0, (float) $leg['flete_liquidacion_ars'], 'La liquidación pagada no cambia.');
        self::assertSame(['EDICION'], array_column($this->audit(), 'accion'));

        // El memo del cliente llegó después: se modifica con motivo, aunque el chofer ya cobró.
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice(['flete_facturacion' => '9000', 'motivo_correccion' => ''])));
        self::assertEquals(2_800.0, (float) $this->leg()['flete_facturacion'], 'Sin motivo no cambia.');
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice(['flete_facturacion' => '9000', 'motivo_correccion' => 'Memo del cliente'])));
        self::assertEquals(9_000.0, (float) $this->leg()['flete_facturacion']);
        self::assertEquals(800_000.0, (float) $this->leg()['flete_liquidacion_ars'], 'La liquidación pagada no cambia.');
        self::assertSame(['EDICION', 'CORRECCION'], array_column($this->audit(), 'accion'));
    }

    public function testTheMissingInvoiceIsNotLoadedByWhoOperatesTripsNorOverACommittedLeg(): void
    {
        $this->withoutInvoice();
        $this->actingAs(11)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertNull($this->leg()['flete_facturacion']);

        $this->charges->active = true;
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertStringContainsString('cargo formalizado', (string) session()->getFlashdata('error'));
        self::assertNull($this->leg()['flete_facturacion']);

        $this->charges->active = false;
        $this->estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertStringContainsString('comprobante', (string) session()->getFlashdata('error'));
        self::assertNull($this->leg()['flete_facturacion']);
    }

    private function withoutInvoice(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)
            ->update(['flete_facturacion' => null, 'flete_facturacion_ars' => null]);
    }

    public function testInvoiceIsBlockedWhenTheLegIsAlreadyCommitted(): void
    {
        $blocks = [
            'cargo formalizado' => function (): void { $this->charges->active = true; },
            'comprobante' => function (): void {
                $this->charges->active = false;
                $this->estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));
            },
        ];
        foreach ($blocks as $message => $arrange) {
            $arrange();
            $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
            self::assertStringContainsString($message, (string) session()->getFlashdata('error'));
            $this->assertLegUnchanged();
        }

        // Con el viaje abierto, un comprobante autorizado también bloquea.
        $this->database->table('viajes_operativos')->where('id', 55)->update(['estado' => 'EN_CURSO']);
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertStringContainsString('no se puede cambiar', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();
    }

    public function testInvoiceRejectsInvalidInputAndTripsOutOfReach(): void
    {
        foreach ([['flete_facturacion' => ''], ['flete_facturacion' => '-1'], ['cotizacion' => ''], ['cotizacion' => '0'], ['moneda' => 'XXX']] as $bad) {
            $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice($bad)));
            self::assertNotSame('', (string) session()->getFlashdata('error'), json_encode($bad, JSON_THROW_ON_ERROR));
            $this->assertLegUnchanged();
        }

        $this->database->table('viajes_operativos')->where('id', 55)->update(['estado' => 'CANCELADO']);
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertStringContainsString('cancelado', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();

        $this->database->table('viajes_operativos')->where('id', 55)->update(['estado' => 'EN_CURSO', 'empresa_id' => 8, 'sucursal_id' => 20]);
        $this->actingAs(14)->post(self::INVOICE_ROUTE, $this->form($this->invoice()));
        self::assertStringContainsString('no está autorizado', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();
    }

    /** @return array<string,mixed> */
    private function leg(): array
    {
        return (array) $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
    }

    /** @return list<array<string,mixed>> */
    private function audit(): array
    {
        return $this->database->table('viaje_operativo_movimientos_auditoria')->get()->getResultArray();
    }

    /** @param array<string,string> $overrides @return array<string,string> */
    private function invoice(array $overrides = []): array
    {
        return array_replace([
            'flete_facturacion' => '2800', 'moneda' => 'USD', 'cotizacion' => '1530', 'motivo_correccion' => 'Flete mal cargado',
        ], $overrides);
    }

    public function testMissingOrShortReasonIsRejectedWithHumanMessageAndNoChanges(): void
    {
        foreach (['', 'abc'] as $reason) {
            $response = $this->actingAs(12)->post(
                'viajes/operativos/55/tramos/9/corregir',
                $this->form($this->payload(['motivo_correccion' => $reason])),
            );

            $response->assertRedirectTo(base_url('viajes/operativos/55'));
            self::assertStringContainsString('motivo', (string) session()->getFlashdata('error'));
            $this->assertLegUnchanged();
        }
    }

    public function testAnOpenTripCannotBeCorrectedThroughThisRoute(): void
    {
        $this->database->table('viajes_operativos')->where('id', 55)->update(['estado' => 'EN_CURSO']);

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload()),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('viaje finalizado', (string) session()->getFlashdata('error'));
        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertSame('ARS', $leg['moneda']);
        self::assertSame(0, $this->database->table('viaje_operativo_movimientos_auditoria')->countAllResults());
    }

    public function testAnAnnulledLegIsBlocked(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update([
            'anulado_at' => '2026-11-06 10:00:00',
            'motivo_anulacion' => 'Carga duplicada',
        ]);

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload()),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('anulado', (string) session()->getFlashdata('error'));
        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertSame('ARS', $leg['moneda']);
        self::assertSame(0, $this->database->table('viaje_operativo_movimientos_auditoria')->countAllResults());
    }

    public function testABilledLegIsBlocked(): void
    {
        $this->estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload()),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('facturación', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();
    }

    public function testATripWithPaidSettlementIsBlocked(): void
    {
        $this->payments->active = ['id' => 7];

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload()),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('liquidación del chofer', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();
    }

    public function testALegWithFormalizedChargeIsBlocked(): void
    {
        $this->charges->active = true;

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/corregir',
            $this->form($this->payload()),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertStringContainsString('cargo formalizado', (string) session()->getFlashdata('error'));
        $this->assertLegUnchanged();
    }

    public function testEndDateRouteRequiresTripsOperationPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        self::assertMatchesRegularExpression(
            "#post\\('viajes/operativos/\\(:num\\)/tramos/\\(:num\\)/fecha-fin',[^\\n]*'OperationalTrips::completeLegEndDate/\\\$1/\\\$2',[^\\n]*'auth', 'permission:viajes\\.operar'#",
            $routes,
        );
    }

    public function testCompletesTheEndDateWithFormalizedChargeAndPaidSettlement(): void
    {
        $this->charges->active = true;
        $this->payments->active = ['id' => 7];
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update(['fecha_fin' => null]);
        $before = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/fecha-fin',
            $this->form(['fecha_fin' => '2026-11-04']),
        );

        $response->assertRedirectTo(base_url('viajes/operativos/55'));
        self::assertSame(
            'La fecha de fin quedó cargada: el tramo ya se puede facturar si el resto de sus datos está completo.',
            (string) session()->getFlashdata('success'),
        );

        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertSame('2026-11-04', $leg['fecha_fin']);
        self::assertSame(12, (int) $leg['updated_by']);
        self::assertEquals((float) $before['flete_facturacion'], (float) $leg['flete_facturacion']);
        self::assertEquals((float) $before['flete_facturacion_ars'], (float) $leg['flete_facturacion_ars']);
        self::assertEquals((float) $before['flete_liquidacion'], (float) $leg['flete_liquidacion']);
        self::assertSame($before['fecha_inicio'], $leg['fecha_inicio']);

        $trip = $this->database->table('viajes_operativos')->where('id', 55)->get()->getRowArray();
        self::assertSame('FINALIZADO', $trip['estado']);
        self::assertSame('2026-11-05 00:00:00', $trip['fecha_regreso_real']);

        $audit = $this->database->table('viaje_operativo_movimientos_auditoria')->get()->getResultArray();
        self::assertCount(1, $audit);
        self::assertSame('TRAMO', $audit[0]['movimiento_tipo']);
        self::assertSame('CORRECCION', $audit[0]['accion']);
        self::assertSame(9, (int) $audit[0]['movimiento_id']);
        self::assertSame(12, (int) $audit[0]['usuario_id']);
        $after = json_decode((string) $audit[0]['datos_nuevos'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2026-11-04', $after['fecha_fin']);
        self::assertSame('Carga de la fecha de fin faltante', $after['motivo_correccion']);
    }

    public function testCompletingTheEndDateReturnsToTheSafePanelRoute(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update(['fecha_fin' => null]);

        $response = $this->actingAs(12)->post(
            'viajes/operativos/55/tramos/9/fecha-fin',
            $this->form(['fecha_fin' => '2026-11-04', 'volver' => '/viajes/operativos?cierre=55']),
        );

        $response->assertRedirectTo(base_url('/viajes/operativos?cierre=55'));
    }

    public function testCompletingTheEndDateWithoutCsrfIsRejectedAndChangesNothing(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update(['fecha_fin' => null]);

        try {
            $this->actingAs(12)->post('viajes/operativos/55/tramos/9/fecha-fin', ['fecha_fin' => '2026-11-04']);
            self::fail('Sin CSRF la carga de fecha debe rechazarse.');
        } catch (SecurityException) {
        }

        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertNull($leg['fecha_fin']);
        self::assertSame(0, $this->database->table('viaje_operativo_movimientos_auditoria')->countAllResults());
    }

    public function testViewerWithoutOperationPermissionCannotCompleteTheEndDate(): void
    {
        $this->database->table('viaje_operativo_tramos')->where('id', 9)->update(['fecha_fin' => null]);

        $this->actingAs(13)
            ->post('viajes/operativos/55/tramos/9/fecha-fin', $this->form(['fecha_fin' => '2026-11-04']))
            ->assertStatus(403);

        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertNull($leg['fecha_fin']);
        self::assertSame(0, $this->database->table('viaje_operativo_movimientos_auditoria')->countAllResults());
    }

    public function testAnInvalidEndDateIsRejectedWithHumanMessageAndNoChanges(): void
    {
        foreach (['', '31/02/2026', '2026-02-31', 'no-es-fecha'] as $value) {
            $this->database->table('viaje_operativo_tramos')->where('id', 9)->update(['fecha_fin' => null]);

            $response = $this->actingAs(12)->post(
                'viajes/operativos/55/tramos/9/fecha-fin',
                $this->form(['fecha_fin' => $value]),
            );

            $response->assertRedirectTo(base_url('viajes/operativos/55'));
            self::assertStringContainsString('fecha', (string) session()->getFlashdata('error'));
            $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
            self::assertNull($leg['fecha_fin']);
            self::assertSame(0, $this->database->table('viaje_operativo_movimientos_auditoria')->countAllResults());
        }
    }

    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    /** @param array<string,mixed> $fields @return array<string,mixed> */
    private function form(array $fields): array
    {
        return $fields + [csrf_token() => csrf_hash()];
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'cliente_id' => '3',
            'km' => '320',
            'toneladas' => '30',
            'moneda' => 'ARS',
            'cotizacion' => '1',
            'flete_facturacion' => '900000',
            'moneda_liquidacion' => 'ARS',
            'modo_liquidacion' => 'MONTO_ACORDADO',
            'flete_liquidacion' => '800000',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-05',
            'observaciones' => 'Corrección auditada',
            'motivo_correccion' => 'Error en el importe del flete',
        ], $overrides);
    }

    private function assertLegUnchanged(): void
    {
        $leg = $this->database->table('viaje_operativo_tramos')->where('id', 9)->get()->getRowArray();
        self::assertNotNull($leg);
        self::assertSame('ARS', $leg['moneda']);
        self::assertEquals(1_000_000.0, (float) $leg['flete_facturacion']);
        self::assertEquals(1_000_000.0, (float) $leg['flete_facturacion_ars']);
        self::assertEquals(800_000.0, (float) $leg['flete_liquidacion']);
    }

    private function buildSchema(): void
    {
        $this->dropTables();

        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL, nombre_fantasia TEXT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE empresa_configuracion_presentacion (empresa_id INTEGER NOT NULL, frontend_profile VARCHAR(50) NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo VARCHAR(20) NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, nombre TEXT NOT NULL, email TEXT NULL, password_hash TEXT NULL, es_superadmin INTEGER NOT NULL DEFAULT 0, activo INTEGER NOT NULL DEFAULT 1, ultimo_acceso DATETIME NULL, deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, descripcion TEXT NULL)');
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY, clave TEXT NOT NULL UNIQUE, descripcion TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_roles (usuario_id INTEGER NOT NULL, rol_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE rol_permisos (rol_id INTEGER NOT NULL, permiso_id INTEGER NOT NULL, created_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_sucursales (usuario_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL)');

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'TSA S.A.', 'nombre_fantasia' => 'TSA', 'estado' => 1, 'deleted_at' => null],
            ['id' => 8, 'razon_social' => 'Otra S.A.', 'nombre_fantasia' => 'Otra', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'codigo' => 'AR', 'nombre' => 'Argentina', 'estado' => 1, 'deleted_at' => null],
            ['id' => 20, 'empresa_id' => 8, 'codigo' => 'BR', 'nombre' => 'Brasil', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'empresa_id' => 7, 'nombre' => 'Operador', 'email' => 'operador@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 7, 'nombre' => 'Consulta', 'email' => 'consulta@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 7, 'nombre' => 'Gerencia', 'email' => 'gerencia@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador de viajes'],
            ['id' => 2, 'nombre' => 'Consulta de viajes'],
            ['id' => 3, 'nombre' => 'Gerencial'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'viajes.ver'],
            ['id' => 2, 'clave' => 'viajes.operar'],
            ['id' => 3, 'clave' => 'viajes.economico.ver'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 13, 'rol_id' => 2],
            ['usuario_id' => 14, 'rol_id' => 3],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 1, 'permiso_id' => 2],
            ['rol_id' => 2, 'permiso_id' => 1],
            ['rol_id' => 3, 'permiso_id' => 1],
            ['rol_id' => 3, 'permiso_id' => 3],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 10],
            ['usuario_id' => 13, 'sucursal_id' => 10],
            ['usuario_id' => 14, 'sucursal_id' => 10],
        ]);

        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT NOT NULL, activo INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->table('clientes')->insert([
            'id' => 3, 'empresa_id' => 7, 'nombre' => 'Cliente Sur', 'activo' => 1, 'deleted_at' => null,
        ]);

        $this->database->query('CREATE TABLE paises (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, activo INTEGER NOT NULL DEFAULT 1)');
        $this->database->query('CREATE TABLE provincias (id INTEGER PRIMARY KEY, pais_id INTEGER NOT NULL, nombre TEXT NOT NULL, activo INTEGER NOT NULL DEFAULT 1)');
        $this->database->query('CREATE TABLE localidades (id INTEGER PRIMARY KEY, provincia_id INTEGER NOT NULL, nombre TEXT NOT NULL, contexto_administrativo TEXT NULL, activo INTEGER NOT NULL DEFAULT 1)');
        $this->database->table('paises')->insert(['id' => 1, 'nombre' => 'Argentina', 'activo' => 1]);
        $this->database->table('provincias')->insert(['id' => 1, 'pais_id' => 1, 'nombre' => 'Santa Fe', 'activo' => 1]);
        $this->database->table('localidades')->insertBatch([
            ['id' => 1, 'provincia_id' => 1, 'nombre' => 'Rosario', 'contexto_administrativo' => 'Rosario', 'activo' => 1],
            ['id' => 2, 'provincia_id' => 1, 'nombre' => 'Córdoba', 'contexto_administrativo' => 'Córdoba', 'activo' => 1],
        ]);

        $this->database->query('CREATE TABLE viajes_monedas (codigo TEXT PRIMARY KEY, nombre TEXT, activo INTEGER DEFAULT 1)');
        $this->database->table('viajes_monedas')->insertBatch([
            ['codigo' => 'BRL', 'nombre' => 'Real', 'activo' => 1],
            ['codigo' => 'USD', 'nombre' => 'Dólar', 'activo' => 1],
        ]);

        $this->database->query('CREATE TABLE viajes_operativos (
            id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, numero INTEGER NOT NULL,
            estado TEXT NOT NULL, fecha_salida_planificada TEXT NOT NULL, fecha_regreso_planificada TEXT NULL,
            fecha_salida_real TEXT NULL, fecha_regreso_real TEXT NULL, km_salida INTEGER NULL, km_regreso INTEGER NULL,
            observaciones TEXT NULL, motivo_cancelacion TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL,
            created_by INTEGER NULL, updated_by INTEGER NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_asignaciones (
            id INTEGER PRIMARY KEY AUTOINCREMENT, viaje_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
            rol TEXT NOT NULL, equipo_id INTEGER NULL, empleado_id INTEGER NULL, desde TEXT NOT NULL, hasta TEXT NULL,
            motivo TEXT NULL, porcentaje_liquidacion REAL NULL, created_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_paradas (
            id INTEGER PRIMARY KEY AUTOINCREMENT, viaje_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
            orden INTEGER NOT NULL, tipo TEXT NOT NULL, cliente_id INTEGER NULL, domicilio_id INTEGER NULL, ubicacion TEXT NOT NULL,
            fecha_estimada TEXT NULL, fecha_real TEXT NULL, descripcion_carga TEXT NULL, cantidad REAL NULL,
            unidad_carga_id INTEGER NULL, observaciones TEXT NULL, created_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_tramos (
            id INTEGER PRIMARY KEY AUTOINCREMENT, viaje_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
            orden INTEGER NOT NULL, codigo_origen_destino INTEGER NULL, localidad_origen_id INTEGER NULL, localidad_destino_id INTEGER NULL,
            cliente_id INTEGER NULL, origen TEXT NOT NULL, destino TEXT NOT NULL, km REAL NULL, toneladas REAL NULL,
            moneda TEXT, cotizacion REAL, moneda_liquidacion TEXT NULL, cotizacion_liquidacion REAL NULL,
            modo_liquidacion TEXT NULL, toneladas_liquidacion REAL NULL, precio_unitario_liquidacion REAL NULL,
            flete_facturacion REAL NULL, flete_facturacion_ars REAL NULL, flete_liquidacion REAL NULL, flete_liquidacion_ars REAL NULL,
            fecha_inicio TEXT NULL, fecha_fin TEXT NULL, observaciones TEXT NULL,
            created_at TEXT NULL, updated_at TEXT NULL, created_by INTEGER NULL, updated_by INTEGER NULL,
            anulado_at TEXT NULL, anulado_por INTEGER NULL, motivo_anulacion TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_movimientos_auditoria (
            id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, sucursal_id INTEGER, viaje_id INTEGER,
            movimiento_tipo TEXT, movimiento_id INTEGER, accion TEXT, datos_anteriores TEXT NULL, datos_nuevos TEXT NULL,
            usuario_id INTEGER NULL, created_at TEXT
        )');

        $this->database->table('viajes_operativos')->insert([
            'id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'numero' => 42, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-11-01 00:00:00', 'fecha_regreso_planificada' => '2026-11-05 00:00:00',
            'fecha_salida_real' => '2026-11-01 00:00:00', 'fecha_regreso_real' => '2026-11-05 00:00:00',
            'km_salida' => 145_300, 'km_regreso' => 145_620, 'observaciones' => null, 'motivo_cancelacion' => null,
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-05 00:00:00',
            'created_by' => 12, 'updated_by' => 12,
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['viaje_id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 7, 'empleado_id' => null, 'desde' => '2026-11-01 00:00:00', 'hasta' => '2026-11-05 00:00:00', 'motivo' => null, 'porcentaje_liquidacion' => null, 'created_at' => '2026-11-01 00:00:00'],
            ['viaje_id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11, 'desde' => '2026-11-01 00:00:00', 'hasta' => '2026-11-05 00:00:00', 'motivo' => null, 'porcentaje_liquidacion' => 14.0, 'created_at' => '2026-11-01 00:00:00'],
        ]);
        $this->database->table('viaje_operativo_paradas')->insertBatch([
            ['viaje_id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'orden' => 1, 'tipo' => 'CARGA', 'ubicacion' => 'Rosario', 'created_at' => '2026-11-01 00:00:00'],
            ['viaje_id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'orden' => 2, 'tipo' => 'DESCARGA', 'ubicacion' => 'Córdoba', 'created_at' => '2026-11-01 00:00:00'],
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 9, 'viaje_id' => 55, 'empresa_id' => 7, 'sucursal_id' => 10, 'orden' => 1,
            'localidad_origen_id' => 1, 'localidad_destino_id' => 2, 'cliente_id' => 3,
            'origen' => 'Rosario', 'destino' => 'Córdoba', 'km' => 320, 'toneladas' => 30,
            'moneda' => 'ARS', 'cotizacion' => 1, 'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1,
            'modo_liquidacion' => 'MONTO_ACORDADO', 'flete_facturacion' => 1_000_000, 'flete_facturacion_ars' => 1_000_000,
            'flete_liquidacion' => 800_000, 'flete_liquidacion_ars' => 800_000,
            'fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-05', 'observaciones' => null,
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
            'created_by' => 12, 'updated_by' => 12, 'anulado_at' => null,
        ]);
    }

    private function dropTables(): void
    {
        $tables = [
            'viaje_operativo_movimientos_auditoria', 'viaje_operativo_tramos', 'viaje_operativo_paradas',
            'viaje_operativo_asignaciones', 'viajes_operativos', 'viajes_monedas',
            'localidades', 'provincias', 'paises', 'clientes',
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas',
        ];
        $forge = Database::forge($this->database);
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }
    }
}

final class CorrectionHttpSettlementPayments implements TripSettlementPaymentRepository
{
    /** @var array<string,mixed>|null */
    public ?array $active = null;

    public function activeForTrip(int $companyId, int $tripId): ?array { return $this->active; }
    public function add(int $tripId, int $companyId, int $branchId, TripSettlementPayment $payment, int $actorUserId): int { return 1; }
    public function void(int $paymentId, int $companyId, int $actorUserId, string $reason): bool { return true; }
}

final class CorrectionHttpFormalizedCharges implements TripLegFormalizedChargeLookup
{
    public bool $active = false;

    public function hasActiveCharge(int $companyId, int $legId): bool { return $this->active; }
}
