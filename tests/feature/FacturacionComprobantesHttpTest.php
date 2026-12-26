<?php

declare(strict_types=1);

use App\Application\Audit\AuditAction;
use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\BuscarClientesFacturacion;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\ConsultarEstadoComprobante;
use App\Application\Facturacion\DescartarComprobantePendiente;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirFacturaDeViaje;
use App\Application\Facturacion\GetComprobanteFicha;
use App\Application\Facturacion\GetComprobanteForm;
use App\Application\Facturacion\GenerateComprobantePdf;
use App\Application\Facturacion\ListComprobantes;
use App\Application\Facturacion\ObtenerParametrosExportacion;
use App\Application\Facturacion\ParametrosExportacion;
use App\Application\Facturacion\Port\ArcaGateway;
use App\Application\Facturacion\Port\ComprobantePdfRenderer;
use App\Application\Facturacion\Port\ExportacionParametrosReader;
use App\Application\Facturacion\PrepararEmisionComprobante;
use App\Application\Facturacion\PrepararFacturaDeViajeForm;
use App\Application\Facturacion\ReintentarEmisionComprobante;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Facturacion\CodeIgniterClienteFiscalReader;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteReadModel;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteRepository;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteViajeRepository;
use App\Infrastructure\Facturacion\CodeIgniterEstadoFacturacionDeViaje;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionUnitOfWork;
use App\Infrastructure\Facturacion\SystemFacturacionClock;
use App\Infrastructure\Trips\CodeIgniterTramoFacturableReader;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;

/**
 * HTTP de Facturación → Comprobantes (H3a).
 *
 * Usa la sesión real (AuthFilter carga el actor desde las tablas de
 * identidad), el caso de uso real de emisión con el repositorio real sobre
 * SQLite y un `ArcaGateway` falso que devuelve autorizado o rechazado. Lo que
 * se prueba es la pantalla: permisos, CSRF, aislamiento por empresa y que un
 * rechazo de ARCA se muestre como resultado y no como error 500.
 */
final class FacturacionComprobantesHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private \CodeIgniter\Database\BaseConnection $database;
    private FacturacionFakeArcaGateway $gateway;
    private FacturacionPayloadCapturingRenderer $renderer;
    private FacturacionPdfRendererFake $pdfRenderer;
    private CodeIgniterComprobanteViajeRepository $vinculos;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        // El grupo `tests` trae DBPrefix; el esquema usa los nombres reales.
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');

        $this->buildIdentitySchema();
        $this->buildFacturacionSchema();
        $this->buildTripSchema();

        $this->gateway = new FacturacionFakeArcaGateway();
        $this->vinculos = new CodeIgniterComprobanteViajeRepository($this->database);
        $emitir = new EmitirComprobante(
            new CodeIgniterComprobanteRepository($this->database),
            new CodeIgniterClienteFiscalReader($this->database),
            new CodeIgniterFacturacionUnitOfWork($this->database),
            new SystemFacturacionClock(),
            $this->gateway,
            new AplicadorResultadoArca(),
        );
        Services::injectMock('emitirComprobante', $emitir);
        Services::injectMock('consultarEstadoComprobante', new ConsultarEstadoComprobante(
            new CodeIgniterComprobanteRepository($this->database),
            new CodeIgniterFacturacionUnitOfWork($this->database),
            new SystemFacturacionClock(),
            $this->gateway,
            new AplicadorResultadoArca(),
            $this->vinculos,
        ));
        Services::injectMock('reintentarEmisionComprobante', new ReintentarEmisionComprobante(
            new CodeIgniterComprobanteRepository($this->database),
            new CodeIgniterClienteFiscalReader($this->database),
            new CodeIgniterFacturacionUnitOfWork($this->database),
            new SystemFacturacionClock(),
            $this->gateway,
            new AplicadorResultadoArca(),
            new CodeIgniterAuditTrail($this->database),
            $this->vinculos,
        ));
        Services::injectMock('descartarComprobantePendiente', new DescartarComprobantePendiente(
            new CodeIgniterComprobanteRepository($this->database),
            new CodeIgniterFacturacionUnitOfWork($this->database),
            new SystemFacturacionClock(),
            $this->gateway,
            new AplicadorResultadoArca(),
            new CodeIgniterAuditTrail($this->database),
            $this->vinculos,
        ));
        Services::injectMock('prepararFacturaDeViajeForm', new PrepararFacturaDeViajeForm(
            new CodeIgniterTramoFacturableReader($this->database),
            new CodeIgniterComprobanteReadModel($this->database),
        ));
        Services::injectMock('emitirFacturaDeViaje', new EmitirFacturaDeViaje(
            new PrepararEmisionComprobante(new CodeIgniterComprobanteReadModel($this->database)),
            $emitir,
            new CodeIgniterTramoFacturableReader($this->database),
            $this->vinculos,
            new CodeIgniterAuditTrail($this->database),
        ));
        Services::injectMock('getOperationalTrip', new GetOperationalTrip(
            new FacturacionTripDetailFakeReadModel($this->tripDetail()),
            null,
            null,
            new CodeIgniterTramoFacturableReader($this->database),
            new CodeIgniterEstadoFacturacionDeViaje($this->database, $this->vinculos),
        ));
        Services::injectMock('renderer', $this->renderer = new FacturacionPayloadCapturingRenderer());
        Services::injectMock('comprobantePdfRenderer', $this->pdfRenderer = new FacturacionPdfRendererFake());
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

    public function testServicesAreWired(): void
    {
        self::assertInstanceOf(ListComprobantes::class, service('listFacturacionComprobantes'));
        self::assertInstanceOf(GetComprobanteFicha::class, service('getFacturacionComprobanteFicha'));
        self::assertInstanceOf(GetComprobanteForm::class, service('getFacturacionComprobanteForm'));
        self::assertInstanceOf(BuscarClientesFacturacion::class, service('buscarClientesFacturacion'));
        self::assertInstanceOf(PrepararEmisionComprobante::class, service('prepararEmisionComprobante'));
        self::assertInstanceOf(GenerateComprobantePdf::class, service('generateComprobantePdf'));
        self::assertInstanceOf(PrepararFacturaDeViajeForm::class, service('prepararFacturaDeViajeForm'));
        self::assertInstanceOf(EmitirFacturaDeViaje::class, service('emitirFacturaDeViaje'));
        self::assertInstanceOf(ObtenerParametrosExportacion::class, service('obtenerParametrosExportacion'));
    }

    public function testAnonymousIsSentToLogin(): void
    {
        $this->get('mantenimiento/facturacion')->assertRedirect();
        $this->get('mantenimiento/facturacion/emitir')->assertRedirect();
        $this->get('mantenimiento/facturacion/clientes?q=Acme')->assertRedirect();
        $this->get('mantenimiento/facturacion/exportacion/parametros')->assertRedirect();
        $this->get('mantenimiento/facturacion/1')->assertRedirect();
        $this->get('mantenimiento/facturacion/1/imprimir')->assertRedirect();
    }

    public function testEveryRouteRequiresItsPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        $expected = [
            "get('facturacion'" => 'facturacion.ver',
            "get('facturacion/emitir'" => 'facturacion.emitir',
            "get('facturacion/clientes'" => 'facturacion.emitir',
            "get('facturacion/exportacion/parametros'" => 'facturacion.emitir',
            "post('facturacion'" => 'facturacion.emitir',
            "post('facturacion/(:num)/consultar'" => 'facturacion.emitir',
            "post('facturacion/(:num)/reintentar'" => 'facturacion.emitir',
            "post('facturacion/(:num)/descartar'" => 'facturacion.emitir',
            "get('facturacion/(:num)/imprimir'" => 'facturacion.imprimir',
            "get('facturacion/(:num)'" => 'facturacion.ver',
        ];

        foreach ($expected as $route => $permission) {
            self::assertMatchesRegularExpression(
                '#\$routes->' . preg_quote($route, '#') . ",[^\\n]*'auth', 'permission:" . preg_quote($permission, '#') . "'#",
                $routes,
                $route,
            );
        }
    }

    public function testViewerSeesListAndFichaButCannotEmit(): void
    {
        $this->insertComprobante(500, 7, 10, 'RECHAZADO', 'fact-manual');

        $this->actingAs(13)->get('mantenimiento/facturacion')->assertStatus(200);
        self::assertSame([500], array_column($this->payload()['data']['rows'], 'id'));

        $this->actingAs(13)->get('mantenimiento/facturacion/500')->assertStatus(200);
        self::assertSame('RECHAZADO', $this->payload()['data']['estado']);

        $this->actingAs(13)->get('mantenimiento/facturacion/emitir')->assertStatus(403);
        $this->actingAs(13)->get('mantenimiento/facturacion/clientes?q=Acme')->assertStatus(403);
        $this->actingAs(13)->post('mantenimiento/facturacion', $this->form($this->formPayload()))->assertStatus(403);
    }

    public function testOperatorEmitsAnAuthorizedInvoiceFromTheScreenAndReachesTheFicha(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload()));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-http-1')
            ->get()->getRowArray();

        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertStringContainsString('CAE 74123456789012', (string) session()->getFlashdata('success'));
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertSame(42, (int) $row['numero']);
        self::assertSame('74123456789012', $row['cae']);
        self::assertSame(200.0, (float) $row['imp_total']);
        self::assertSame(0.0, (float) $row['imp_iva']);
        $historial = $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $row['id'])
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $historial);
        self::assertSame('PENDIENTE', $historial[0]['estado']);
        self::assertSame('Enviado a ARCA: esperando la respuesta.', $historial[0]['detalle']);
        self::assertSame('AUTORIZADO', $historial[1]['estado']);

        $sent = $this->gateway->authorized[0];
        self::assertSame(11, $sent->tipoComprobante);
        self::assertSame(1, $sent->condicionIvaReceptorId);
        self::assertSame('30712345678', $sent->docNro);
        self::assertSame('200.00', $sent->impTotal);
        self::assertSame('0.00', $sent->impIva);
        self::assertCount(1, $sent->alicuotasIva);
        self::assertSame('0.00', $sent->alicuotasIva[0]['importe']);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload();
        self::assertSame('AUTORIZADO', $ficha['data']['estado']);
        self::assertSame('74123456789012', $ficha['data']['cae']);
        self::assertSame('Factura C', $ficha['data']['tipo_label']);
        self::assertSame('Acme S.A.', $ficha['data']['cliente']['nombre']);
        self::assertCount(2, $ficha['data']['historial']);
        self::assertSame('PENDIENTE', $ficha['data']['historial'][0]['estado']);
        self::assertSame('AUTORIZADO', $ficha['data']['historial'][1]['estado']);
    }

    public function testOperatorEmitsABillOfServicesWithTheThreeServiceDates(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-servicios',
            'concepto' => '2',
            'fecha_servicio_desde' => '2026-12-01',
            'fecha_servicio_hasta' => '2026-12-10',
            'fecha_vencimiento_pago' => '2026-12-20',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-servicios')
            ->get()->getRowArray();

        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertSame('2026-12-01', substr((string) $row['fecha_servicio_desde'], 0, 10));
        self::assertSame('2026-12-10', substr((string) $row['fecha_servicio_hasta'], 0, 10));
        self::assertSame('2026-12-20', substr((string) $row['fecha_vencimiento_pago'], 0, 10));

        $sent = $this->gateway->authorized[0];
        self::assertSame(2, $sent->concepto);
        self::assertSame('2026-12-01', $sent->fechaServicioDesde?->format('Y-m-d'));
        self::assertSame('2026-12-10', $sent->fechaServicioHasta?->format('Y-m-d'));
        self::assertSame('2026-12-20', $sent->fechaVencimientoPago?->format('Y-m-d'));

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('2026-12-01', $ficha['fecha_servicio_desde']);
        self::assertSame('2026-12-20', $ficha['fecha_vencimiento_pago']);
    }

    public function testAServiceBillWithoutAllDatesIsRejectedBeforeThePortal(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-servicios-sin-fechas',
            'concepto' => '2',
            'fecha_servicio_desde' => '2026-12-01',
            'fecha_servicio_hasta' => '2026-12-10',
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('fecha de vencimiento del pago', (string) session()->getFlashdata('error'));
        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testAProductBillDiscardsTheServiceDatesEvenIfTheFormSendsThem(): void
    {
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-productos-con-fechas',
            'concepto' => '1',
            'fecha_servicio_desde' => '2026-12-01',
            'fecha_servicio_hasta' => '2026-12-10',
            'fecha_vencimiento_pago' => '2026-12-20',
        ])))->assertRedirect();

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-productos-con-fechas')
            ->get()->getRowArray();

        self::assertNotNull($row);
        self::assertNull($row['fecha_servicio_desde']);
        self::assertNull($row['fecha_servicio_hasta']);
        self::assertNull($row['fecha_vencimiento_pago']);
        self::assertNull($this->gateway->authorized[0]->fechaServicioDesde);
    }

    public function testArcaRejectionIsAResultAndAppearsInTheFicha(): void
    {
        $this->gateway->mode = 'rechazado';

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-http-rechazo',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-http-rechazo')
            ->get()->getRowArray();

        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertStringContainsString('ARCA rechazó el comprobante', (string) session()->getFlashdata('warning'));
        self::assertSame('RECHAZADO', $row['estado']);
        self::assertNull($row['cae']);
        self::assertNull($row['numero']);

        $historial = $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $row['id'])
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $historial);
        self::assertSame('PENDIENTE', $historial[0]['estado']);
        self::assertSame('Enviado a ARCA: esperando la respuesta.', $historial[0]['detalle']);
        self::assertSame('RECHAZADO', $historial[1]['estado']);
        self::assertSame('10016', $historial[1]['codigo']);
        self::assertSame('El comprobante no cumple con los requisitos.', $historial[1]['detalle']);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload();
        self::assertSame('RECHAZADO', $ficha['data']['estado']);
        self::assertStringContainsString('rechazó', $ficha['data']['resultado']['titulo']);
        self::assertStringContainsString('no cumple con los requisitos', $ficha['data']['resultado']['detalle']);
        self::assertSame('10016', $ficha['data']['historial'][1]['codigo']);
    }

    public function testClientWithoutFiscalDataIsBlockedBeforeThePortal(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'cliente_id' => '11',
            'referencia_externa' => 'fact-sin-fiscal',
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('tipo de documento fiscal', (string) session()->getFlashdata('error'));
        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testSameExternalReferenceProducesOneComprobante(): void
    {
        $payload = $this->formPayload(['referencia_externa' => 'fact-idempotente']);

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload))
            ->assertRedirect();
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload))
            ->assertRedirect();

        self::assertSame(1, $this->database->table('comprobantes_venta')->where('external_reference', 'fact-idempotente')->countAllResults());
        self::assertCount(1, $this->gateway->authorized, 'La segunda referencia no debe llamar de nuevo al portal.');
        self::assertStringContainsString('ya estaba emitido', (string) session()->getFlashdata('success'));
    }

    public function testPostWithoutCsrfIsRejected(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->formPayload());
    }

    public function testNegativeAmountsAndEmptyLinesAreRejectedBeforeThePortal(): void
    {
        $negative = $this->formPayload([
            'referencia_externa' => 'fact-negativa',
            'renglones' => [[
                'descripcion' => 'Servicio',
                'cantidad' => '-1',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '1',
            ]],
        ]);
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($negative))
            ->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('Renglón 1', (string) session()->getFlashdata('error'));

        $empty = $this->formPayload(['referencia_externa' => 'fact-vacia', 'renglones' => []]);
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($empty))
            ->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('al menos un renglón', (string) session()->getFlashdata('error'));

        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testListFiltersAndNeverLeaksAnotherCompany(): void
    {
        $this->insertComprobante(500, 7, 10, 'RECHAZADO', 'fact-propia', '2026-12-01');
        $this->insertComprobante(501, 8, 12, 'AUTORIZADO', 'fact-ajena', '2026-12-01');

        $this->actingAs(13)->get('mantenimiento/facturacion?estado=RECHAZADO')->assertStatus(200);
        $payload = $this->payload();
        self::assertSame([500], array_column($payload['data']['rows'], 'id'));
        self::assertSame(1, $payload['data']['pagination']['total']);

        $this->actingAs(13)->get('mantenimiento/facturacion?q=Otra')->assertStatus(200);
        self::assertSame([], $this->payload()['data']['rows']);

        $this->actingAs(13)->get('mantenimiento/facturacion/501')->assertRedirectTo(base_url('mantenimiento/facturacion'));
        self::assertStringContainsString('no existe o no pertenece', (string) session()->getFlashdata('error'));
    }

    public function testAuthorizedComprobanteIsPrintedAsPdfForOperator(): void
    {
        $this->insertComprobante(600, 7, 10, 'AUTORIZADO', 'fact-pdf');

        $response = $this->actingAs(12)->get('mantenimiento/facturacion/600/imprimir');

        $response->assertStatus(200);
        self::assertStringContainsString('application/pdf', (string) $response->response()->getHeaderLine('Content-Type'));
        self::assertStringContainsString('inline;', (string) $response->response()->getHeaderLine('Content-Disposition'));
        self::assertStringStartsWith('%PDF-1.4 prueba', (string) $response->response()->getBody());
        self::assertSame('74000000000001', $this->pdfRenderer->recibidoComprobante['comprobante']['cae'] ?? null);
    }

    public function testPrintingWithoutThePrintPermissionIsForbidden(): void
    {
        $this->insertComprobante(600, 7, 10, 'AUTORIZADO', 'fact-pdf');

        $this->actingAs(13)->get('mantenimiento/facturacion/600/imprimir')->assertStatus(403);
    }

    public function testPrintingAnotherTenantComprobanteIsNotAllowed(): void
    {
        $this->insertComprobante(601, 8, 12, 'AUTORIZADO', 'fact-ajena-pdf');

        $response = $this->actingAs(12)->get('mantenimiento/facturacion/601/imprimir');

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/601'));
        self::assertStringContainsString('no existe o no pertenece', (string) session()->getFlashdata('error'));
    }

    public function testFichaOnlyOffersReprintForAnAuthorizedComprobante(): void
    {
        $this->insertComprobante(600, 7, 10, 'AUTORIZADO', 'fact-pdf');
        $this->insertComprobante(602, 7, 10, 'RECHAZADO', 'fact-no-pdf');

        $this->actingAs(12)->get('mantenimiento/facturacion/600')->assertStatus(200);
        $autorizado = $this->payload()['data'];
        self::assertTrue($autorizado['reimpresionDisponible']);
        self::assertNull($autorizado['avisoReimpresion']);

        $this->actingAs(12)->get('mantenimiento/facturacion/602')->assertStatus(200);
        $rechazado = $this->payload()['data'];
        self::assertFalse($rechazado['reimpresionDisponible']);
        self::assertStringContainsString('autorizado', (string) $rechazado['avisoReimpresion']);

        $this->actingAs(13)->get('mantenimiento/facturacion/600')->assertStatus(200);
        $sinPermiso = $this->payload()['data'];
        self::assertFalse($sinPermiso['reimpresionDisponible']);
        self::assertStringContainsString('No tenés permiso', (string) $sinPermiso['avisoReimpresion']);
    }

    public function testAutocompleteReturnsOnlyCompanyClientsAndTheFiscalFlag(): void
    {
        $response = $this->actingAs(12)->get('mantenimiento/facturacion/clientes?q=Acme');
        $response->assertStatus(200);
        $payload = json_decode((string) $response->getJSON(), true);

        self::assertCount(1, $payload['clientes']);
        self::assertSame(10, $payload['clientes'][0]['id']);
        self::assertSame('Acme S.A.', $payload['clientes'][0]['nombre']);
        self::assertSame('30-71234567-8', $payload['clientes'][0]['documento']);
        self::assertSame(80, $payload['clientes'][0]['tipo_documento']);
        self::assertSame(1, $payload['clientes'][0]['condicion_iva_id']);
        self::assertTrue($payload['clientes'][0]['puede_facturar']);

        $incomplete = json_decode((string) $this->actingAs(12)->get('mantenimiento/facturacion/clientes?q=Cliente')->getJSON(), true);
        self::assertSame(11, $incomplete['clientes'][0]['id']);
        self::assertFalse($incomplete['clientes'][0]['puede_facturar']);

        $short = json_decode((string) $this->actingAs(12)->get('mantenimiento/facturacion/clientes?q=A')->getJSON(), true);
        self::assertSame([], $short['clientes']);

        $other = json_decode((string) $this->actingAs(12)->get('mantenimiento/facturacion/clientes?q=Otra')->getJSON(), true);
        self::assertSame([], $other['clientes'], 'No expone clientes de otra empresa.');
    }

    public function testCompanyWithoutBillingConnectionGetsAConfigurableMessage(): void
    {
        $this->gateway->mode = 'sin-conexion';

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-sin-conexion',
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        $error = (string) session()->getFlashdata('error');
        self::assertStringContainsString('conexión de facturación', $error);
        self::assertStringContainsString('H4', $error);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testPortalDownLeavesTheComprobantePendingAndInvitesToCheckIt(): void
    {
        $this->gateway->mode = 'caido';

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-portal-caido',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-portal-caido')
            ->get()->getRowArray();

        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('PENDIENTE', $row['estado']);
        self::assertStringContainsString('quedó pendiente', (string) session()->getFlashdata('warning'));
        self::assertStringContainsString('No reemitas con otra referencia', (string) session()->getFlashdata('warning'));
    }

    public function testPendingComprobanteCanBeRefreshedFromTheFicha(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-consultar',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-consultar')
            ->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);

        $this->gateway->statusMode = 'autorizado';

        $response = $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/consultar',
            $this->form([]),
        );

        $actualizado = $this->database->table('comprobantes_venta')
            ->where('id', $row['id'])
            ->get()->getRowArray();

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $actualizado['estado']);
        self::assertSame(77, (int) $actualizado['numero']);
        self::assertSame('74123456789013', $actualizado['cae']);
        self::assertStringContainsString('CAE', (string) session()->getFlashdata('success'));
    }

    public function testRetryAndDiscardRequireEmitPermissionAndCompanyScope(): void
    {
        $this->insertComprobante(600, 8, 10, 'PENDIENTE', 'fact-otra-empresa');

        $this->actingAs(13)->post('mantenimiento/facturacion/600/reintentar', $this->form([]))->assertStatus(403);
        $this->actingAs(13)->post('mantenimiento/facturacion/600/descartar', $this->form(['motivo' => 'Motivo suficiente']))->assertStatus(403);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion/600/reintentar', $this->form([]));
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/600'));
        self::assertStringContainsString('no pertenece a la empresa', (string) session()->getFlashdata('error'));
        self::assertCount(0, $this->gateway->authorized);
    }

    public function testRetryFromFichaResendsPendingWithSameReference(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-reintentar',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-reintentar')
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);

        $this->gateway->mode = 'autorizado';
        $this->gateway->statusMode = 'no_recibida';

        $response = $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/reintentar',
            $this->form([]),
        );

        $actualizado = $this->database->table('comprobantes_venta')
            ->where('id', $row['id'])
            ->get()->getRowArray();

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $actualizado['estado']);
        self::assertSame('fact-reintentar', $this->gateway->authorized[1]->externalReference);

        $auditoria = $this->database->table('auditoria')->get()->getResultArray();
        $reintento = array_filter(
            $auditoria,
            static fn (array $fila): bool => str_contains((string) json_encode($fila), 'facturacion.emision_reintentada'),
        );
        self::assertCount(1, $reintento);
    }

    public function testDiscardFromFichaRequiresMotivoWaitsTenMinutesAndAudits(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-descartar',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-descartar')
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);

        $this->gateway->mode = 'autorizado';
        $this->gateway->statusMode = 'no_recibida';

        // Recién creado: todavía no se puede descartar.
        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/descartar',
            $this->form(['motivo' => 'Se cargó dos veces el mismo viaje.']),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertStringContainsString('menos de 10 minutos', (string) session()->getFlashdata('error'));

        // Motivo corto rechazado por el caso de uso.
        $campos = $this->database->getFieldNames('comprobantes_venta_estados');
        $columnaFecha = in_array('fecha', $campos, true) ? 'fecha' : 'created_at';
        $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $row['id'])
            ->update([$columnaFecha => '2026-12-01 00:00:00']);

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/descartar',
            $this->form(['motivo' => 'abc']),
        );
        self::assertStringContainsString('al menos 5 caracteres', (string) session()->getFlashdata('error'));

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/descartar',
            $this->form(['motivo' => 'Se cargó dos veces el mismo viaje.']),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $actualizado = $this->database->table('comprobantes_venta')
            ->where('id', $row['id'])
            ->get()->getRowArray();
        self::assertSame('ERROR', $actualizado['estado']);

        $historial = $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $row['id'])
            ->orderBy('id', 'DESC')
            ->get()->getResultArray();
        self::assertSame('ERROR', $historial[0]['estado']);
        self::assertSame('DESCARTADO', $historial[0]['codigo']);
        self::assertSame('Se cargó dos veces el mismo viaje.', $historial[0]['detalle']);

        $auditoria = $this->database->table('auditoria')->get()->getResultArray();
        $descarte = array_filter(
            $auditoria,
            static fn (array $fila): bool => str_contains((string) json_encode($fila), 'facturacion.comprobante_descartado'),
        );
        self::assertCount(1, $descarte);

        self::assertSame(
            'Comprobante descartado. Si era de un viaje, ya podés volver a facturarlo.',
            (string) session()->getFlashdata('success'),
        );

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('Comprobante descartado', $ficha['resultado']['titulo']);
        self::assertSame('Se cargó dos veces el mismo viaje.', $ficha['resultado']['detalle']);
        self::assertSame('DESCARTADO', $ficha['resultado']['codigo']);
    }

    public function testRefreshPendingNoRecibidaShowsTheSameGuidanceAsTheFicha(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-consultar-no-recibida',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-consultar-no-recibida')
            ->get()->getRowArray();
        self::assertNotNull($row);

        $this->gateway->statusMode = 'no_recibida';

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/consultar',
            $this->form([]),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $aviso = (string) session()->getFlashdata('warning');
        self::assertStringContainsString('La factura no llegó a ARCA. Podés reintentarla o descartarla.', $aviso);
        self::assertStringNotContainsString('consultá el estado', $aviso);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('NO_RECIBIDA', $ficha['resultado']['codigo']);
        self::assertTrue($ficha['puedeReintentar']);
        self::assertTrue($ficha['puedeDescartar']);
    }

    public function testRefreshPendingInProcessShowsTheNewGuidanceToWait(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-consultar-en-proceso',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-consultar-en-proceso')
            ->get()->getRowArray();
        self::assertNotNull($row);

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/consultar',
            $this->form([]),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $aviso = (string) session()->getFlashdata('warning');
        self::assertStringContainsString(
            'Todavía se está procesando. Consultá el estado en unos minutos; si sigue igual después de 10, reintentá la emisión.',
            $aviso,
        );
    }

    public function testRetryPendingWithPortalDownShowsTheUncertainGuidance(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-reintentar-portal-caido',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-reintentar-portal-caido')
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);

        $this->gateway->mode = 'caido';
        $this->gateway->statusMode = 'no_recibida';

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/reintentar',
            $this->form([]),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $aviso = (string) session()->getFlashdata('warning');
        self::assertStringContainsString(
            'ARCA pudo haberla autorizado. No hagas otra factura por este viaje. Reintentá: el sistema comprueba antes de emitir. Si sigue igual, verificá el comprobante en ARCA.',
            $aviso,
        );

        $actualizado = $this->database->table('comprobantes_venta')
            ->where('id', $row['id'])
            ->get()->getRowArray();
        self::assertSame('PENDIENTE', $actualizado['estado']);
    }

    /**
     * @dataProvider comprobantesReenviados
     * @param array<string,mixed> $overrides
     */
    public function testRetryResendsSameDtoRebuiltFromPersistedComprobante(int $tipo, string $referencia, array $overrides): void
    {
        $this->gateway->mode = 'caido';

        $payload = $this->formPayload(array_replace([
            'referencia_externa' => $referencia,
            'tipo_comprobante' => (string) $tipo,
            'fecha' => '2026-12-11',
        ], $overrides));

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload))->assertRedirect();

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', $referencia)
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('PENDIENTE', $row['estado']);
        self::assertSame($tipo, (int) $row['tipo_comprobante']);
        self::assertCount(1, $this->gateway->authorized);
        $original = $this->gateway->authorized[0];

        // Relectura real desde la base: el reintento arma el DTO con esto.
        $persistido = (new CodeIgniterComprobanteRepository($this->database))->findForUpdate(7, (int) $row['id']);
        self::assertNotNull($persistido);
        self::assertSame($referencia, $persistido->referenciaExterna()->valor());
        self::assertSame($tipo, $persistido->tipoComprobante());

        $this->gateway->mode = 'autorizado';
        $this->gateway->statusMode = 'no_recibida';

        $this->actingAs(12)->post(
            'mantenimiento/facturacion/' . $row['id'] . '/reintentar',
            $this->form([]),
        )->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $actualizado = $this->database->table('comprobantes_venta')
            ->where('id', $row['id'])
            ->get()->getRowArray();
        self::assertSame('AUTORIZADO', $actualizado['estado']);
        self::assertCount(2, $this->gateway->authorized);
        self::assertEquals($original, $this->gateway->authorized[1]);
    }

    /** @return iterable<string, array{0:int,1:string,2:array<string,mixed>}> */
    public static function comprobantesReenviados(): iterable
    {
        yield 'Factura A' => [1, 'fact-reenvio-a', [
            'cliente_id' => '10',
            'tipo_comprobante' => '1',
            'renglones' => [[
                'descripcion' => 'Servicio de transporte',
                'cantidad' => '2',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '2',
            ]],
        ]];

        yield 'Factura C' => [11, 'fact-reenvio-c', [
            'cliente_id' => '10',
            'tipo_comprobante' => '11',
        ]];

        yield 'Factura E' => [19, 'fact-reenvio-e', [
            'cliente_id' => '18',
            'tipo_comprobante' => '19',
            'moneda' => 'DOL',
            'cotizacion' => '1191,7390',
            'exportacion' => [
                'tipo_expo' => '1',
                'forma_pago' => '1',
                'incoterms' => 'FOB',
                'incoterms_ds' => 'Puerto de Asunción',
                'idioma_cbte' => '1',
                'fecha_pago' => '',
                'permiso_existente' => '',
            ],
            'renglones' => [[
                'descripcion' => 'Producto de exportación',
                'cantidad' => '1',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '2',
                'umed' => '1',
                'codigo_exportacion' => 'COD-9',
                'bonificacion' => '10,00',
            ]],
        ]];
    }

    public function testSuperAdminWithoutCompanyCannotOperateBilling(): void
    {
        $this->actingAs(15)->get('mantenimiento/facturacion')->assertStatus(403);
    }

    public function testUserWithoutAnyBillingPermissionIsDeniedListAndFicha(): void
    {
        $this->insertComprobante(500, 7, 10, 'AUTORIZADO', 'fact-sin-permiso');

        $this->actingAs(14)->get('mantenimiento/facturacion')->assertStatus(403);
        $this->actingAs(14)->get('mantenimiento/facturacion/500')->assertStatus(403);
    }

    public function testTripDetailShowsTheBillingStateAndTheInvoiceLink(): void
    {
        $this->insertComprobante(700, 7, 10, 'AUTORIZADO', 'fact-detalle-viaje');
        foreach ([11, 12] as $tramoId) {
            $this->database->table('comprobantes_venta_viajes')->insert([
                'empresa_id' => 7,
                'comprobante_id' => 700,
                'viaje_id' => 1,
                'tramo_id' => $tramoId,
                'cliente_id' => 10,
                'importe_facturado' => '1000.00',
            ]);
        }

        $this->actingAs(12)->get('viajes/operativos/1')->assertStatus(200);
        $detalle = $this->payload()['data'];

        self::assertSame('facturado', $detalle['facturacion']['estado']);
        self::assertSame('Facturado', $detalle['facturacion']['estado_label']);
        self::assertTrue($detalle['facturacion']['puede_emitir']);
        self::assertSame(700, $detalle['legs'][0]['facturacion']['comprobante_id']);
        self::assertSame('74000000000001', $detalle['legs'][0]['facturacion']['cae']);
        self::assertSame('00001600', $detalle['legs'][0]['facturacion']['numero_visible']);
        self::assertFalse($detalle['legs'][0]['puede_facturar']);
        self::assertArrayHasKey('billingCreate', $detalle['links']);
        self::assertArrayHasKey('billingBase', $detalle['links']);
    }

    public function testPrefillFromTripOpensTheFormWithClientAndOneLinePerLeg(): void
    {
        $this->actingAs(12)->get('mantenimiento/facturacion/emitir?viaje=1&tramos[]=11&tramos[]=12')
            ->assertStatus(200);

        $prefill = $this->payload()['data']['prefill'];
        self::assertSame(1, $prefill['viaje_id']);
        self::assertSame(9, $prefill['viaje_numero']);
        self::assertSame([11, 12], $prefill['tramos']);
        self::assertSame(10, $prefill['cliente_id']);
        self::assertSame('Acme S.A.', $prefill['cliente_nombre']);
        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('2026-12-10', $prefill['fecha_servicio_desde']);
        self::assertSame('2026-12-10', $prefill['fecha_servicio_hasta']);
        self::assertSame(date('Y-m-d'), $prefill['fecha_vencimiento_pago']);
        self::assertCount(2, $prefill['renglones']);
        self::assertSame('Flete viaje #9 tramo 1: Oberá - Posadas', $prefill['renglones'][0]['descripcion']);
        self::assertSame('1000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('1500.00', $prefill['total_neto']);
    }

    public function testPrefillFromTripOffersReturnToTheClosingPanelWhenRequested(): void
    {
        $volver = '/viajes/operativos?estado=FINALIZADO&orden=asc&cierre=1';
        $this->actingAs(12)->get('mantenimiento/facturacion/emitir?viaje=1&tramos[]=11&volver=' . rawurlencode($volver))
            ->assertStatus(200);

        $back = $this->payload()['data']['back'];
        self::assertSame(base_url('viajes/operativos?estado=FINALIZADO&orden=asc&cierre=1'), $back['href']);
        self::assertSame('Volver al cierre del viaje', $back['label']);
    }

    public function testPrefillIgnoresAnExternalOrNonPanelReturnUrl(): void
    {
        foreach ([
            'https://evil.example/phish',
            '//evil.example/viajes/operativos',
            '/viajes/operativos/1',
            '/mantenimiento/viajes/operativos',
        ] as $volver) {
            $this->actingAs(12)->get('mantenimiento/facturacion/emitir?viaje=1&tramos[]=11&volver=' . rawurlencode($volver))
                ->assertStatus(200);
            self::assertArrayNotHasKey('back', $this->payload()['data'], $volver);
        }
    }

    public function testPrefillFromUsdLegsOpensTheFormInDollars(): void
    {
        $this->actingAs(12)->get('mantenimiento/facturacion/emitir?viaje=1&tramos[]=14&tramos[]=15')
            ->assertStatus(200);

        $prefill = $this->payload()['data']['prefill'];
        self::assertSame('DOL', $prefill['moneda']);
        self::assertSame('1000.0000', $prefill['cotizacion']);
        self::assertSame('5000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('2500.5000', $prefill['renglones'][1]['precio_unitario']);
        self::assertSame('7500.50', $prefill['total_neto']);
    }

    public function testOperatorEmitsInDollarsFromUsdLegs(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-dol',
            'viaje' => '1',
            'tramos' => ['14', '15'],
            'moneda' => 'DOL',
            'cotizacion' => '1000.0000',
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 4: Posadas → Rosario', 'cantidad' => '1', 'precio_unitario' => '5000', 'alicuota_iva_id' => '1'],
                ['descripcion' => 'Flete viaje #9 tramo 5: Rosario → Córdoba', 'cantidad' => '1', 'precio_unitario' => '2500.5', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-viaje-dol')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('DOL', $row['moneda']);
        self::assertSame('1000.0000', number_format((float) $row['cotizacion'], 4, '.', ''));
        self::assertSame('DOL', $this->gateway->authorized[0]->moneda);
        self::assertSame('7500.50', $this->gateway->authorized[0]->impNeto);

        $links = $this->database->table('comprobantes_venta_viajes')
            ->where('comprobante_id', $row['id'])
            ->orderBy('tramo_id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $links);
        self::assertSame(14, (int) $links[0]['tramo_id']);
        self::assertSame('5000.00', number_format((float) $links[0]['importe_facturado'], 2, '.', ''));
        self::assertSame(15, (int) $links[1]['tramo_id']);
        self::assertSame('2500.50', number_format((float) $links[1]['importe_facturado'], 2, '.', ''));
    }

    public function testEmittingInDollarsFromArsLegsIsRejectedWithoutCreatingAComprobante(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-dol-ars',
            'viaje' => '1',
            'tramos' => ['11'],
            'moneda' => 'DOL',
            'cotizacion' => '1000.0000',
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '5000', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('Para facturar en dólares', (string) session()->getFlashdata('error'));
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testPrefillRejectsLegsOfDifferentClients(): void
    {
        $response = $this->actingAs(12)->get('mantenimiento/facturacion/emitir?viaje=1&tramos[]=11&tramos[]=13');

        $response->assertRedirectTo(base_url('viajes/operativos/1'));
        self::assertStringContainsString('clientes distintos', (string) session()->getFlashdata('error'));
    }

    public function testOperatorEmitsFromTripAndTheLegsAppearInTheFicha(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-1',
            'viaje' => '1',
            'tramos' => ['11', '12'],
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '1000', 'alicuota_iva_id' => '1'],
                ['descripcion' => 'Flete viaje #9 tramo 2: Posadas → Encarnación', 'cantidad' => '1', 'precio_unitario' => '500', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-viaje-1')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $row['estado']);

        $links = $this->database->table('comprobantes_venta_viajes')
            ->where('comprobante_id', $row['id'])
            ->orderBy('tramo_id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $links);
        self::assertSame(11, (int) $links[0]['tramo_id']);
        self::assertSame('1000.00', number_format((float) $links[0]['importe_facturado'], 2, '.', ''));
        self::assertSame(12, (int) $links[1]['tramo_id']);
        self::assertSame('500.00', number_format((float) $links[1]['importe_facturado'], 2, '.', ''));

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertCount(1, $ficha['viajes']);
        self::assertSame(1, $ficha['viajes'][0]['viaje_id']);
        self::assertSame(9, $ficha['viajes'][0]['viaje_numero']);
        self::assertCount(2, $ficha['viajes'][0]['tramos']);
        self::assertSame('1500.00', $ficha['viajes'][0]['total']);
    }

    public function testEmittingFromATripOfAnotherCompanyIsRejected(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-cruzado',
            'viaje' => '2',
            'tramos' => ['21'],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('El viaje solicitado no existe o no está autorizado.', (string) session()->getFlashdata('error'));
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testEmittingFromATripRequiresTheTripsPermission(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-sin-viajes',
            'viaje' => '1',
            'tramos' => ['11'],
        ]);

        $response = $this->actingAs(16)->post('mantenimiento/facturacion', $this->form($payload));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('permiso para consultar el viaje', (string) session()->getFlashdata('error'));
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testArcaRejectionDoesNotLinkTheLegs(): void
    {
        $this->gateway->mode = 'rechazado';

        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-rechazo',
            'viaje' => '1',
            'tramos' => ['11'],
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '1000', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload))->assertRedirect();

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-viaje-rechazo')
            ->get()->getRowArray();
        self::assertSame('RECHAZADO', $row['estado']);
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testConsultingARejectedPendingEmissionReleasesTheLeg(): void
    {
        $this->gateway->mode = 'caido';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-viaje-pendiente',
            'viaje' => '1',
            'tramos' => ['11'],
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '1000', 'alicuota_iva_id' => '1'],
            ],
        ])))->assertRedirect();

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-viaje-pendiente')
            ->get()->getRowArray();
        self::assertSame('PENDIENTE', $row['estado']);
        self::assertSame(1, $this->database->table('comprobantes_venta_viajes')->countAllResults());

        $this->gateway->statusMode = 'rechazado';
        $this->actingAs(12)->post('mantenimiento/facturacion/' . $row['id'] . '/consultar', $this->form([]))
            ->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));

        $actualizado = $this->database->table('comprobantes_venta')->where('id', $row['id'])->get()->getRowArray();
        self::assertSame('RECHAZADO', $actualizado['estado']);
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testEmisionDeViajeConImporteDistintoSinConfirmarSeRechazaYConservaLoCargado(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-diferencia',
            'viaje' => '1',
            'tramos' => ['11'],
            'observaciones' => '<u>Monto revisado</u>',
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '900', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        $error = (string) session()->getFlashdata('error');
        self::assertStringContainsString('900.00 PES', $error);
        self::assertStringContainsString('1000.00 PES', $error);
        self::assertStringContainsString('confirmá la diferencia', $error);
        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
        self::assertSame(0, $this->database->table('auditoria')->countAllResults());

        $oldInput = session()->getFlashdata('_ci_old_input');
        self::assertIsArray($oldInput);
        self::assertSame('1', (string) ($oldInput['post']['viaje'] ?? ''));
        self::assertSame('900', (string) ($oldInput['post']['renglones'][0]['precio_unitario'] ?? ''));
        self::assertSame('<u>Monto revisado</u>', $oldInput['post']['observaciones'] ?? null);

        $this->withSession([
            'usuario_id' => 12,
            '_ci_old_input' => $oldInput,
            '__ci_vars' => ['_ci_old_input' => 'new'],
        ]);
        $this->get('mantenimiento/facturacion/emitir')->assertStatus(200);
        $old = $this->payload()['data']['old'];
        self::assertSame('900', $old['renglones'][0]['precio_unitario']);
        self::assertSame('<u>Monto revisado</u>', $old['observaciones']);
    }

    public function testEmisionDeViajeConfirmadaEmiteYRegistraLaAuditoriaDeLaDiferencia(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-viaje-confirmada',
            'viaje' => '1',
            'tramos' => ['11'],
            'confirma_diferencia' => '1',
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '900', 'alicuota_iva_id' => '1'],
            ],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-viaje-confirmada')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertCount(1, $this->gateway->authorized);
        self::assertSame(
            1,
            $this->database->table('comprobantes_venta_viajes')
                ->where('empresa_id', 7)
                ->where('comprobante_id', (int) $row['id'])
                ->countAllResults(),
        );

        $auditoria = $this->database->table('auditoria')
            ->where('accion', AuditAction::FACTURACION_DIFERENCIA_IMPORTE_CONFIRMADA->value)
            ->get()->getResultArray();
        self::assertCount(1, $auditoria);
        self::assertSame('comprobantes_venta', $auditoria[0]['entidad']);
        self::assertSame((string) $row['id'], (string) $auditoria[0]['entidad_id']);
        self::assertSame(7, (int) $auditoria[0]['empresa_id']);
        self::assertSame(12, (int) $auditoria[0]['actor_usuario_id']);
        $before = json_decode((string) $auditoria[0]['valores_anteriores'], true);
        $after = json_decode((string) $auditoria[0]['valores_nuevos'], true);
        self::assertSame(['suma_fletes' => '1000.00'], $before);
        self::assertSame([
            'neto_facturado' => '900.00',
            'moneda' => 'PES',
            'viaje_id' => 1,
            'tramos' => [11],
        ], $after);
    }

    public function testTrasUnErrorElOldConservaLaConfirmacionDeDiferencia(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-viaje-old-confirma',
            'viaje' => '1',
            'tramos' => ['11'],
            'confirma_diferencia' => '1',
            'observaciones' => str_repeat('a', 5001),
            'renglones' => [
                ['descripcion' => 'Flete viaje #9 tramo 1: Oberá → Posadas', 'cantidad' => '1', 'precio_unitario' => '900', 'alicuota_iva_id' => '1'],
            ],
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        $oldInput = session()->getFlashdata('_ci_old_input');
        self::assertIsArray($oldInput);
        self::assertSame('1', (string) ($oldInput['post']['confirma_diferencia'] ?? ''));

        $this->withSession([
            'usuario_id' => 12,
            '_ci_old_input' => $oldInput,
            '__ci_vars' => ['_ci_old_input' => 'new'],
        ]);
        $this->get('mantenimiento/facturacion/emitir')->assertStatus(200);
        $old = $this->payload()['data']['old'];
        self::assertSame('1', $old['confirma_diferencia']);
        self::assertSame('900', $old['renglones'][0]['precio_unitario']);
    }

    public function testOperatorEmitsWithCommaDecimalsAndPersistsCanonicalValues(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-coma-decimal',
            'renglones' => [[
                'descripcion' => 'Flete con coma decimal',
                'cantidad' => '1,5',
                'precio_unitario' => '250,00',
                'alicuota_iva_id' => '1',
            ]],
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-coma-decimal')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame(375.0, (float) $row['imp_total']);

        $detalle = $this->database->table('comprobantes_venta_detalle')
            ->where('comprobante_id', $row['id'])
            ->get()->getRowArray();
        self::assertNotNull($detalle);
        self::assertEquals(1.5, (float) $detalle['cantidad']);
        self::assertEquals(250.0, (float) $detalle['precio_unitario']);
        self::assertSame(375.0, (float) $detalle['importe']);
    }

    public function testPostFromTripWithoutCsrfIsRejected(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->formPayload([
            'referencia_externa' => 'fact-viaje-sin-csrf',
            'viaje' => '1',
            'tramos' => ['11'],
        ]));
    }

    public function testEmiteConDescripcionYObservacionesEnriquecidasSaneadas(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-enriquecido',
            'observaciones' => '<script>alert(1)</script><u>Conforme</u>',
            'renglones' => [[
                'descripcion' => '<strong>Servicio</strong><br><em>detalle</em>',
                'cantidad' => '2',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '1',
            ]],
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-enriquecido')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertSame('<u>Conforme</u>', $row['observaciones']);

        $detalle = $this->database->table('comprobantes_venta_detalle')
            ->where('comprobante_id', $row['id'])
            ->get()->getRowArray();
        self::assertSame('<strong>Servicio</strong><br><em>detalle</em>', $detalle['descripcion']);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('<u>Conforme</u>', $ficha['observaciones']);
        self::assertSame('<strong>Servicio</strong><br><em>detalle</em>', $ficha['renglones'][0]['descripcion']);
    }

    public function testLasObservacionesSobrevivenAlRechazoYElDetalleQuedaEnElHistorialYElResultado(): void
    {
        $this->gateway->mode = 'rechazado';

        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-enriquecido-rechazo',
            'observaciones' => '<u>Conforme del usuario</u>',
        ])))->assertRedirect();

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-enriquecido-rechazo')
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('RECHAZADO', $row['estado']);
        self::assertSame('<u>Conforme del usuario</u>', $row['observaciones'], 'Las observaciones del usuario no se pisan con el detalle de ARCA.');

        $historial = $this->database->table('comprobantes_venta_estados')
            ->where('comprobante_id', $row['id'])
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $historial);
        self::assertSame('PENDIENTE', $historial[0]['estado']);
        self::assertSame('Enviado a ARCA: esperando la respuesta.', $historial[0]['detalle']);
        self::assertSame('RECHAZADO', $historial[1]['estado']);
        self::assertSame('El comprobante no cumple con los requisitos.', $historial[1]['detalle']);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('<u>Conforme del usuario</u>', $ficha['observaciones']);
        self::assertSame('El comprobante no cumple con los requisitos.', $ficha['resultado']['detalle']);
        self::assertCount(2, $ficha['historial']);
        self::assertSame('RECHAZADO', $ficha['historial'][1]['estado']);
        self::assertSame('El comprobante no cumple con los requisitos.', $ficha['historial'][1]['detalle']);
    }

    public function testObservacionesDeMasDe5000CaracteresVisiblesSonRechazadasSinComprobante(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-obs-larga',
            'observaciones' => str_repeat('a', 5001),
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('Las observaciones admiten hasta 5000 caracteres.', (string) session()->getFlashdata('error'));
        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testDescripcionVaciaOSoloFormatoEsRechazadaSinLlamarAArca(): void
    {
        foreach (['', '<br><strong> </strong>'] as $index => $descripcion) {
            $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
                'referencia_externa' => 'fact-desc-vacia-' . $index,
                'renglones' => [[
                    'descripcion' => $descripcion,
                    'cantidad' => '1',
                    'precio_unitario' => '100',
                    'alicuota_iva_id' => '1',
                ]],
            ])));

            $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
            self::assertStringContainsString('El renglón 1 necesita una descripción.', (string) session()->getFlashdata('error'));
        }

        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testMonedaExtranjeraExigeTipoDeCambioReal(): void
    {
        $vacia = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-dol-vacia',
            'moneda' => 'DOL',
            'cotizacion' => '',
        ])));
        $vacia->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('tipo de cambio (cotización)', (string) session()->getFlashdata('error'));

        $uno = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-dol-uno',
            'moneda' => 'DOL',
            'cotizacion' => '1.0000',
        ])));
        $uno->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        self::assertStringContainsString('no puede quedar en 1,0000 para moneda extranjera', (string) session()->getFlashdata('error'));

        self::assertCount(0, $this->gateway->authorized);
        self::assertSame(0, $this->database->table('comprobantes_venta')->countAllResults());

        $valida = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-dol-valida',
            'moneda' => 'DOL',
            'cotizacion' => '1180,50',
        ])));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-dol-valida')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $valida->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('1180.5000', number_format((float) $row['cotizacion'], 4, '.', ''));
        self::assertSame('1180.5000', $this->gateway->authorized[0]->cotizacion);
    }

    public function testTrasUnErrorElOldConservaObservacionesYDescripcionesHtml(): void
    {
        $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-old-enriquecido',
            'observaciones' => '<u>Conforme</u>',
            'renglones' => [[
                'descripcion' => '<strong>Servicio</strong>',
                'cantidad' => '-1',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '1',
            ]],
        ])))->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));

        // El FeatureTest no arrastra el flash entre requests: se siembra el
        // `_ci_old_input` capturado del POST como flashdata de la sesión del GET.
        $oldInput = session()->getFlashdata('_ci_old_input');
        self::assertIsArray($oldInput);
        self::assertSame('<u>Conforme</u>', $oldInput['post']['observaciones'] ?? null);
        self::assertSame('<strong>Servicio</strong>', $oldInput['post']['renglones'][0]['descripcion'] ?? null);

        $this->withSession([
            'usuario_id' => 12,
            '_ci_old_input' => $oldInput,
            '__ci_vars' => ['_ci_old_input' => 'new'],
        ]);
        $this->get('mantenimiento/facturacion/emitir')->assertStatus(200);
        $old = $this->payload()['data']['old'];

        self::assertSame('<u>Conforme</u>', $old['observaciones']);
        self::assertSame('<strong>Servicio</strong>', $old['renglones'][0]['descripcion']);
    }

    public function testElTextoEnriquecidoFuncionaParaLosTresTiposEmitibles(): void
    {
        foreach ([1, 6, 11] as $tipo) {
            $referencia = 'fact-enriquecido-tipo-' . $tipo;

            $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
                'referencia_externa' => $referencia,
                'tipo_comprobante' => (string) $tipo,
                'observaciones' => '<u>Conforme tipo ' . $tipo . '</u>',
                'renglones' => [[
                    'descripcion' => '<strong>Servicio</strong> tipo ' . $tipo,
                    'cantidad' => '1',
                    'precio_unitario' => '100',
                    'alicuota_iva_id' => '1',
                ]],
            ])))->assertRedirect();

            $row = $this->database->table('comprobantes_venta')
                ->where('external_reference', $referencia)
                ->get()->getRowArray();
            self::assertNotNull($row, 'Tipo ' . $tipo . ': el comprobante debe crearse.');
            self::assertSame('<u>Conforme tipo ' . $tipo . '</u>', $row['observaciones']);

            $detalle = $this->database->table('comprobantes_venta_detalle')
                ->where('comprobante_id', $row['id'])
                ->get()->getRowArray();
            self::assertSame('<strong>Servicio</strong> tipo ' . $tipo, $detalle['descripcion']);
        }

        self::assertCount(3, $this->gateway->authorized);
    }

    public function testFormOffersFacturaEAndExportParametersLink(): void
    {
        $this->actingAs(12)->get('mantenimiento/facturacion/emitir')->assertStatus(200);
        $payload = $this->payload()['data'];

        $tipos = array_column($payload['tipos'], 'label', 'value');
        self::assertSame('Factura E', $tipos[19] ?? null);
        self::assertSame(19, $payload['tipos'][array_search(19, array_column($payload['tipos'], 'value'), true)]['value']);
        self::assertArrayHasKey('exportParameters', $payload['links']);
        self::assertStringContainsString(
            'mantenimiento/facturacion/exportacion/parametros',
            $payload['links']['exportParameters'],
        );
        self::assertArrayHasKey('clientesMaestros', $payload['links']);
        self::assertStringEndsWith(
            '/viajes/maestros',
            $payload['links']['clientesMaestros'],
        );
    }

    public function testOperatorEmitsFacturaEWithExternalClientExportDataAndReachesTheFicha(): void
    {
        $payload = $this->formPayload([
            'referencia_externa' => 'fact-e-http',
            'cliente_id' => '18',
            'tipo_comprobante' => '19',
            'concepto' => '1',
            'fecha' => '2026-12-11',
            'moneda' => 'DOL',
            'cotizacion' => '1191,7390',
            'observaciones' => '<u>Exportación conforme</u>',
            'exportacion' => [
                'tipo_expo' => '1',
                'forma_pago' => '1',
                'incoterms' => 'FOB',
                'incoterms_ds' => 'Puerto de Asunción',
                'idioma_cbte' => '1',
                'fecha_pago' => '',
                'permiso_existente' => '',
            ],
            'renglones' => [[
                'descripcion' => '<strong>Producto</strong> de exportación',
                'cantidad' => '1',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '2',
                'umed' => '1',
                'codigo_exportacion' => 'COD-9',
                'bonificacion' => '10,00',
            ]],
        ]);

        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($payload));

        $row = $this->database->table('comprobantes_venta')
            ->where('external_reference', 'fact-e-http')
            ->get()->getRowArray();
        self::assertNotNull($row);
        $response->assertRedirectTo(base_url('mantenimiento/facturacion/' . $row['id']));
        self::assertSame('AUTORIZADO', $row['estado']);
        self::assertSame(19, (int) $row['tipo_comprobante']);
        self::assertSame('DOL', $row['moneda']);
        self::assertSame('1191.7390', number_format((float) $row['cotizacion'], 4, '.', ''));
        self::assertSame('90.00', number_format((float) $row['imp_total'], 2, '.', ''));
        self::assertSame('90.00', number_format((float) $row['imp_neto'], 2, '.', ''));
        self::assertSame('0.00', number_format((float) $row['imp_iva'], 2, '.', ''));
        self::assertSame(1, (int) $row['tipo_expo']);
        self::assertSame(200, (int) $row['dst_cmp']);
        self::assertSame('Paraguay', $row['dst_cmp_nombre']);
        self::assertSame('Avda. Mariscal López 1234, Asunción', $row['domicilio_cliente']);
        self::assertSame('800123456', $row['cuit_pais_cliente']);
        self::assertSame('1', $row['forma_pago']);
        self::assertSame('FOB', $row['incoterms']);
        self::assertSame('Puerto de Asunción', $row['incoterms_ds']);
        self::assertSame(1, (int) $row['idioma_cbte']);
        self::assertSame('N', $row['permiso_existente']);
        self::assertSame('<u>Exportación conforme</u>', $row['observaciones']);

        $detalle = $this->database->table('comprobantes_venta_detalle')
            ->where('comprobante_id', $row['id'])
            ->get()->getRowArray();
        self::assertNotNull($detalle);
        self::assertNull($detalle['alicuota_iva_id']);
        self::assertSame('0.000', number_format((float) $detalle['alicuota_porcentaje'], 3, '.', ''));
        self::assertSame(1, (int) $detalle['umed']);
        self::assertSame('COD-9', $detalle['codigo_exportacion']);
        self::assertSame('10.00', number_format((float) $detalle['bonificacion'], 2, '.', ''));
        self::assertSame('<strong>Producto</strong> de exportación', $detalle['descripcion']);

        $sent = $this->gateway->authorized[0];
        self::assertSame(19, $sent->tipoComprobante);
        self::assertSame('DOL', $sent->moneda);
        self::assertSame(9, $sent->condicionIvaReceptorId);
        self::assertSame([], $sent->alicuotasIva);
        self::assertNotNull($sent->exportacion);
        self::assertSame(200, $sent->exportacion->dstCmp);
        self::assertSame('N', $sent->exportacion->permisoExistente);
        self::assertSame('COD-9', $sent->exportacion->items[0]['codigo']);
        self::assertSame('10.00', $sent->exportacion->items[0]['bonificacion']);

        $this->actingAs(12)->get('mantenimiento/facturacion/' . $row['id'])->assertStatus(200);
        $ficha = $this->payload()['data'];
        self::assertSame('Factura E', $ficha['tipo_label']);
        self::assertSame('Bienes', $ficha['exportacion']['tipo_expo_label']);
        self::assertSame('Paraguay', $ficha['exportacion']['dst_cmp_nombre']);
        self::assertSame('FOB', $ficha['exportacion']['incoterms']);
        self::assertSame(1, $ficha['renglones'][0]['umed']);
        self::assertSame('COD-9', $ficha['renglones'][0]['codigo_exportacion']);
    }

    public function testExportParametersEndpointReturnsCataloguesOrHumanErrorAndRequiresPermission(): void
    {
        Services::injectMock('obtenerParametrosExportacion', new ObtenerParametrosExportacion(
            new FacturacionExportParametersFakeReader(new ParametrosExportacion(
                [['codigo' => '200', 'descripcion' => 'Paraguay']],
                [['codigo' => '1', 'descripcion' => 'Unidades']],
                [['codigo' => 'FOB', 'descripcion' => 'Free On Board']],
                [['codigo' => '1', 'descripcion' => 'Español']],
                '1191.7390',
            ))
        ));

        $ok = $this->actingAs(12)->get('mantenimiento/facturacion/exportacion/parametros');
        $ok->assertStatus(200);
        $body = json_decode((string) $ok->getJSON(), true);
        self::assertSame('Paraguay', $body['countries'][0]['descripcion']);
        self::assertSame('Unidades', $body['units'][0]['descripcion']);
        self::assertSame('FOB', $body['incoterms'][0]['codigo']);
        self::assertSame('Español', $body['languages'][0]['descripcion']);
        self::assertSame('1191.7390', $body['dol_quotation']);

        $this->actingAs(13)->get('mantenimiento/facturacion/exportacion/parametros')->assertStatus(403);
        $this->actingAs(13)->get('mantenimiento/facturacion/exportacion/parametros');

        Services::injectMock('obtenerParametrosExportacion', new ObtenerParametrosExportacion(
            new FacturacionExportParametersFakeReader(null)
        ));
        $error = $this->actingAs(12)->get('mantenimiento/facturacion/exportacion/parametros');
        $error->assertStatus(422);
        $errorBody = json_decode((string) $error->getJSON(), true);
        self::assertStringContainsString('facturacion electronica', $errorBody['message'] ?? '');
    }

    public function testFacturaEInvalidDataPreservesExportFieldsInOldInput(): void
    {
        $response = $this->actingAs(12)->post('mantenimiento/facturacion', $this->form($this->formPayload([
            'referencia_externa' => 'fact-e-old',
            'cliente_id' => '18',
            'tipo_comprobante' => '19',
            'conceder' => '',
            'moneda' => 'DOL',
            'cotizacion' => '1191.7390',
            'exportacion' => [
                'tipo_expo' => '2',
                'forma_pago' => '2',
                'incoterms' => 'FOB',
                'incoterms_ds' => 'Puerto',
                'idioma_cbte' => '2',
                'fecha_pago' => '2026-12-20',
                'permiso_existente' => '',
            ],
            'renglones' => [[
                'descripcion' => 'Producto exportado',
                'cantidad' => '-1',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '1',
                'umed' => '1',
                'codigo_exportacion' => 'COD-OLD',
                'bonificacion' => '2,50',
            ]],
        ])));

        $response->assertRedirectTo(base_url('mantenimiento/facturacion/emitir'));
        $oldInput = session()->getFlashdata('_ci_old_input');
        self::assertIsArray($oldInput);
        self::assertSame('2', (string) ($oldInput['post']['exportacion']['tipo_expo'] ?? ''));
        self::assertSame('2', (string) ($oldInput['post']['exportacion']['forma_pago'] ?? ''));
        self::assertSame('FOB', (string) ($oldInput['post']['exportacion']['incoterms'] ?? ''));
        self::assertSame('1', (string) ($oldInput['post']['renglones'][0]['umed'] ?? ''));
        self::assertSame('COD-OLD', (string) ($oldInput['post']['renglones'][0]['codigo_exportacion'] ?? ''));
        self::assertSame('2,50', (string) ($oldInput['post']['renglones'][0]['bonificacion'] ?? ''));

        $this->withSession([
            'usuario_id' => 12,
            '_ci_old_input' => $oldInput,
            '__ci_vars' => ['_ci_old_input' => 'new'],
        ]);
        $this->get('mantenimiento/facturacion/emitir')->assertStatus(200);
        $old = $this->payload()['data']['old'];
        self::assertSame('2', $old['exportacion']['tipo_expo']);
        self::assertSame('2026-12-20', $old['exportacion']['fecha_pago']);
        self::assertSame('COD-OLD', $old['renglones'][0]['codigo_exportacion']);
        self::assertSame('2,50', $old['renglones'][0]['bonificacion']);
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
    private function formPayload(array $overrides = []): array
    {
        $payload = [
            'cliente_id' => '10',
            'tipo_comprobante' => '11',
            'punto_venta' => '1',
            'concepto' => '1',
            'fecha' => '2026-12-11',
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'referencia_externa' => 'fact-http-1',
            'renglones' => [[
                'descripcion' => 'Servicio de transporte',
                'cantidad' => '2',
                'precio_unitario' => '100',
                'alicuota_iva_id' => '1',
            ]],
        ];

        return array_replace($payload, $overrides);
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return $this->renderer->data['appPayload'] ?? [];
    }

    /** @return array<string,mixed> */
    private function tripDetail(): array
    {
        return [
            'company' => ['name' => 'TSA S.A.'],
            'trip' => [
                'id' => 1, 'numero' => 9, 'estado' => 'EN_CURSO', 'estado_label' => 'En curso',
                'sucursal_id' => 1, 'sucursal' => 'Oberá', 'km_salida' => 1000, 'km_regreso' => null,
            ],
            'assignments' => [],
            'legs' => [
                [
                    'id' => 11, 'orden' => 1, 'origen' => 'Oberá', 'destino' => 'Posadas',
                    'fecha_inicio' => '2026-12-09', 'fecha_fin' => '2026-12-10',
                    'flete_facturacion_ars' => 1000.0, 'flete_liquidacion_ars' => 800.0,
                ],
                [
                    'id' => 12, 'orden' => 2, 'origen' => 'Posadas', 'destino' => 'Encarnación',
                    'fecha_inicio' => '2026-12-09', 'fecha_fin' => '2026-12-10',
                    'flete_facturacion_ars' => 500.0, 'flete_liquidacion_ars' => 400.0,
                ],
            ],
            'cancelled_legs' => [],
            'stops' => [],
            'fuel' => [],
            'expenses' => [],
            'cashMovements' => [],
            'otherEarnings' => [],
            'logbook' => [],
            'settlement_payment' => null,
            'options' => [],
        ];
    }

    private function insertComprobante(
        int $id,
        int $companyId,
        int $clienteId,
        string $estado,
        string $reference,
        string $fecha = '2026-12-01',
    ): void {
        $this->database->table('comprobantes_venta')->insert([
            'id' => $id,
            'empresa_id' => $companyId,
            'cliente_id' => $clienteId,
            'tipo_comprobante' => 11,
            'punto_venta' => 1,
            'numero' => $estado === 'AUTORIZADO' ? 900 + $id : null,
            'external_reference' => $reference,
            'fecha' => $fecha,
            'concepto' => 1,
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'imp_total' => '100.00',
            'imp_neto' => '100.00',
            'imp_iva' => '0.00',
            'estado' => $estado,
            'cae' => $estado === 'AUTORIZADO' ? '74000000000001' : null,
            'anulado' => 0,
            'emisor_cuit' => '23280597864',
            'emisor_razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'emisor_domicilio' => 'Concepción del Uruguay 2064',
            'emisor_condicion_iva_id' => 1,
            'emisor_ingresos_brutos' => '9146718849',
            'emisor_inicio_actividades' => '2009-07-01',
            'emisor_cuit_certificado' => '20233472035',
        ]);
    }

    private function buildIdentitySchema(): void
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
            ['id' => 1, 'empresa_id' => 7, 'codigo' => 'OB', 'nombre' => 'Oberá', 'estado' => 1, 'deleted_at' => null],
            ['id' => 9, 'empresa_id' => 8, 'codigo' => 'PO', 'nombre' => 'Posadas', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'empresa_id' => 7, 'nombre' => 'Operador', 'email' => 'operador@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 7, 'nombre' => 'Consulta', 'email' => 'consulta@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 7, 'nombre' => 'Sin permisos', 'email' => 'sinpermisos@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 15, 'empresa_id' => null, 'nombre' => 'Superadmin', 'email' => 'super@example.test', 'activo' => 1, 'es_superadmin' => 1, 'deleted_at' => null],
            ['id' => 16, 'empresa_id' => 7, 'nombre' => 'Factura sin viajes', 'email' => 'factura@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador de facturación'],
            ['id' => 2, 'nombre' => 'Consulta de facturación'],
            ['id' => 3, 'nombre' => 'Sin permisos'],
            ['id' => 4, 'nombre' => 'Solo facturación'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'facturacion.ver'],
            ['id' => 2, 'clave' => 'facturacion.emitir'],
            ['id' => 3, 'clave' => 'facturacion.imprimir'],
            ['id' => 4, 'clave' => 'viajes.ver'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 13, 'rol_id' => 2],
            ['usuario_id' => 14, 'rol_id' => 3],
            ['usuario_id' => 16, 'rol_id' => 4],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 1, 'permiso_id' => 2],
            ['rol_id' => 1, 'permiso_id' => 3],
            ['rol_id' => 1, 'permiso_id' => 4],
            ['rol_id' => 2, 'permiso_id' => 1],
            ['rol_id' => 2, 'permiso_id' => 4],
            ['rol_id' => 4, 'permiso_id' => 2],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 1],
            ['usuario_id' => 13, 'sucursal_id' => 1],
            ['usuario_id' => 14, 'sucursal_id' => 1],
            ['usuario_id' => 16, 'sucursal_id' => 1],
        ]);
    }

    private function buildFacturacionSchema(): void
    {
        $this->database->query(
            'CREATE TABLE clientes ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre VARCHAR(255) NOT NULL, '
            . 'identificacion_fiscal VARCHAR(50) NULL, identificacion_fiscal_tipo INT NULL, '
            . 'condicion_iva_receptor_id INT NULL, activo TINYINT DEFAULT 1, deleted_at DATETIME NULL, '
            . 'direccion VARCHAR(500) NULL, localidad VARCHAR(255) NULL, provincia VARCHAR(255) NULL, '
            . 'pais_exportacion_codigo VARCHAR(10) NULL, pais_exportacion_nombre VARCHAR(100) NULL, '
            . 'domicilio_exportacion VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, '
            . 'id_impositivo_extranjero VARCHAR(50) NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_referencias_contables ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo_arca INT NOT NULL, '
            . 'nombre VARCHAR(100) NOT NULL, porcentaje DECIMAL(6,3) NOT NULL, activo TINYINT DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, cliente_id INTEGER NOT NULL, '
            . 'tipo_comprobante INT NOT NULL, punto_venta INT NOT NULL, numero INT NULL, '
            . 'external_reference VARCHAR(64) NOT NULL, fecha DATE NOT NULL, concepto INT NOT NULL, '
            . "moneda VARCHAR(3) NOT NULL DEFAULT 'PES', cotizacion DECIMAL(18,4) NOT NULL DEFAULT 1, "
            . 'imp_total DECIMAL(18,2) NOT NULL DEFAULT 0, imp_neto DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_iva DECIMAL(18,2) NOT NULL DEFAULT 0, imp_trib DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_tot_conc DECIMAL(18,2) NOT NULL DEFAULT 0, imp_op_ex DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . "estado VARCHAR(20) NOT NULL DEFAULT 'BORRADOR', cae VARCHAR(20) NULL, "
            . 'cae_vencimiento DATE NULL, observaciones TEXT NULL, anulado TINYINT DEFAULT 0, '
            . 'anulacion_motivo VARCHAR(255) NULL, emisor_cuit VARCHAR(11) NULL, '
            . 'emisor_razon_social VARCHAR(180) NULL, emisor_domicilio VARCHAR(240) NULL, '
            . 'emisor_condicion_iva_id INT NULL, emisor_ingresos_brutos VARCHAR(40) NULL, '
            . 'emisor_inicio_actividades DATE NULL, emisor_cuit_certificado VARCHAR(11) NULL, '
            . 'fecha_servicio_desde DATE NULL, fecha_servicio_hasta DATE NULL, fecha_vencimiento_pago DATE NULL, '
            . 'tipo_expo TINYINT NULL, dst_cmp INT NULL, dst_cmp_nombre VARCHAR(100) NULL, '
            . 'domicilio_cliente VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, id_impositivo VARCHAR(50) NULL, '
            . 'forma_pago VARCHAR(50) NULL, incoterms VARCHAR(3) NULL, incoterms_ds VARCHAR(20) NULL, '
            . 'idioma_cbte TINYINT NULL, fecha_pago DATE NULL, permiso_existente VARCHAR(1) NULL, '
            . 'created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query('CREATE UNIQUE INDEX uq_comprobantes_venta_referencia ON comprobantes_venta (empresa_id, external_reference)');
        $this->database->query(
            'CREATE TABLE comprobantes_venta_detalle ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, comprobante_id INTEGER NOT NULL, secuencia INT NOT NULL, '
            . 'descripcion TEXT NOT NULL, cantidad DECIMAL(18,4) NOT NULL, '
            . 'precio_unitario DECIMAL(18,4) NOT NULL, importe DECIMAL(18,2) NOT NULL, '
            . 'alicuota_iva_id INT NULL, alicuota_porcentaje DECIMAL(6,3) NULL, equipo_id INT NULL, '
            . 'umed INT NULL, codigo_exportacion VARCHAR(50) NULL, bonificacion DECIMAL(18,2) NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_estados ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, comprobante_id INTEGER NOT NULL, estado VARCHAR(20) NOT NULL, '
            . 'fecha DATETIME NOT NULL, codigo VARCHAR(20) NULL, detalle TEXT NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_emisores ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL UNIQUE, cuit VARCHAR(11) NOT NULL, '
            . 'razon_social VARCHAR(180) NOT NULL, nombre_fantasia VARCHAR(180) NULL, domicilio VARCHAR(240) NOT NULL, '
            . 'localidad VARCHAR(120) NOT NULL, provincia VARCHAR(120) NOT NULL, codigo_postal VARCHAR(20) NOT NULL, '
            . 'condicion_iva_id INT NOT NULL, ingresos_brutos VARCHAR(40) NULL, inicio_actividades DATE NULL, '
            . 'activo TINYINT DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE auditoria ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INT NULL, sucursal_id INT NULL, '
            . 'actor_usuario_id INT NULL, actor_empresa_id INT NULL, alcance VARCHAR(20) NOT NULL, '
            . 'accion VARCHAR(100) NOT NULL, entidad VARCHAR(100) NOT NULL, entidad_id VARCHAR(100) NULL, '
            . 'valores_anteriores TEXT NULL, valores_nuevos TEXT NULL, motivo VARCHAR(255) NULL, '
            . 'ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL, request_id VARCHAR(36) NULL, '
            . 'fecha DATETIME NOT NULL, created_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_conexiones ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL UNIQUE, base_url TEXT NOT NULL, '
            . 'ambiente TEXT NOT NULL, api_key_cifrada TEXT NOT NULL, timeout_segundos INTEGER DEFAULT 60, '
            . 'cuit_emisor VARCHAR(11) NULL, activo INTEGER DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL)'
        );

        $this->database->table('facturacion_emisores')->insertBatch([
            [
                'empresa_id' => 7, 'cuit' => '23280597864', 'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
                'nombre_fantasia' => 'TSA', 'domicilio' => 'Concepción del Uruguay 2064', 'localidad' => 'Oberá',
                'provincia' => 'Misiones', 'codigo_postal' => '3360', 'condicion_iva_id' => 1,
                'ingresos_brutos' => '9146718849', 'inicio_actividades' => '2009-07-01', 'activo' => 1,
            ],
            [
                'empresa_id' => 8, 'cuit' => '20111111112', 'razon_social' => 'Otra S.A.',
                'nombre_fantasia' => 'Otra', 'domicilio' => 'Posadas 100', 'localidad' => 'Posadas',
                'provincia' => 'Misiones', 'codigo_postal' => '3300', 'condicion_iva_id' => 1,
                'ingresos_brutos' => null, 'inicio_actividades' => null, 'activo' => 1,
            ],
        ]);

        $this->database->table('clientes')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'nombre' => 'Acme S.A.', 'identificacion_fiscal' => '30-71234567-8', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 7, 'nombre' => 'Cliente Incompleto', 'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null, 'condicion_iva_receptor_id' => null, 'activo' => 1, 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 8, 'nombre' => 'Otra Empresa SRL', 'identificacion_fiscal' => '20111111114', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => null],
            ['id' => 17, 'empresa_id' => 7, 'nombre' => 'Otro Cliente S.A.', 'identificacion_fiscal' => '20111111116', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('clientes')->insert([
            'id' => 18, 'empresa_id' => 7, 'nombre' => 'Exportadora Sur SRL',
            'identificacion_fiscal' => '123456789', 'identificacion_fiscal_tipo' => 99,
            'condicion_iva_receptor_id' => 9, 'activo' => 1, 'deleted_at' => null,
            'pais_exportacion_codigo' => '200', 'pais_exportacion_nombre' => 'Paraguay',
            'domicilio_exportacion' => 'Avda. Mariscal López 1234, Asunción',
            'cuit_pais_cliente' => '800123456', 'id_impositivo_extranjero' => 'PY-800123456',
        ]);
        $this->database->table('facturacion_referencias_contables')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'codigo_arca' => 3, 'nombre' => 'IVA 0%', 'porcentaje' => '0.000', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 7, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
            ['id' => 3, 'empresa_id' => 8, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
        ]);
    }

    private function buildTripSchema(): void
    {
        $this->database->query(
            'CREATE TABLE viajes_operativos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'numero INTEGER NOT NULL, estado VARCHAR(20) NOT NULL)'
        );
        $this->database->query(
            'CREATE TABLE viaje_operativo_tramos ('
            . 'id INTEGER PRIMARY KEY, viaje_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL, '
            . 'sucursal_id INTEGER NOT NULL, orden INTEGER NOT NULL, cliente_id INTEGER NULL, '
            . 'origen VARCHAR(200) NOT NULL, destino VARCHAR(200) NOT NULL, fecha_fin DATE NULL, '
            . "moneda CHAR(3) NOT NULL DEFAULT 'ARS', cotizacion DECIMAL(18,6) NOT NULL DEFAULT 1, "
            . 'flete_facturacion DECIMAL(18,4) NOT NULL DEFAULT 0, '
            . 'flete_facturacion_ars DECIMAL(18,4) NOT NULL DEFAULT 0, anulado_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_viajes ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, '
            . 'comprobante_id INTEGER NOT NULL, viaje_id INTEGER NOT NULL, tramo_id INTEGER NOT NULL, '
            . 'cliente_id INTEGER NOT NULL, importe_facturado DECIMAL(18,2) NOT NULL, created_at DATETIME NULL)'
        );
        $this->database->query('CREATE UNIQUE INDEX uq_comprobantes_venta_viajes_tramo ON comprobantes_venta_viajes (empresa_id, tramo_id)');

        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'numero' => 9, 'estado' => 'EN_CURSO'],
            ['id' => 2, 'empresa_id' => 8, 'sucursal_id' => 9, 'numero' => 10, 'estado' => 'EN_CURSO'],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 11, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 1, 'cliente_id' => 10, 'origen' => 'Oberá', 'destino' => 'Posadas', 'fecha_fin' => '2026-12-10', 'flete_facturacion_ars' => '1000.0000', 'anulado_at' => null],
            ['id' => 12, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 2, 'cliente_id' => 10, 'origen' => 'Posadas', 'destino' => 'Encarnación', 'fecha_fin' => '2026-12-10', 'flete_facturacion_ars' => '500.0000', 'anulado_at' => null],
            ['id' => 13, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 3, 'cliente_id' => 17, 'origen' => 'Encarnación', 'destino' => 'Asunción', 'fecha_fin' => '2026-12-10', 'flete_facturacion_ars' => '700.0000', 'anulado_at' => null],
            ['id' => 21, 'viaje_id' => 2, 'empresa_id' => 8, 'sucursal_id' => 9, 'orden' => 1, 'cliente_id' => 12, 'origen' => 'Posadas', 'destino' => 'Corrientes', 'fecha_fin' => '2026-12-10', 'flete_facturacion_ars' => '900.0000', 'anulado_at' => null],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 14, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 4, 'cliente_id' => 10, 'origen' => 'Posadas', 'destino' => 'Rosario', 'fecha_fin' => '2026-12-10', 'moneda' => 'USD', 'cotizacion' => '1000.000000', 'flete_facturacion' => '5000.0000', 'flete_facturacion_ars' => '5000000.0000', 'anulado_at' => null],
            ['id' => 15, 'viaje_id' => 1, 'empresa_id' => 7, 'sucursal_id' => 1, 'orden' => 5, 'cliente_id' => 10, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'fecha_fin' => '2026-12-10', 'moneda' => 'USD', 'cotizacion' => '1000.000000', 'flete_facturacion' => '2500.5000', 'flete_facturacion_ars' => '2500500.0000', 'anulado_at' => null],
        ]);
    }

    private function dropTables(): void
    {
        $tables = [
            'auditoria', 'comprobantes_venta_viajes', 'viaje_operativo_tramos', 'viajes_operativos',
            'comprobantes_venta_estados', 'comprobantes_venta_detalle', 'comprobantes_venta',
            'facturacion_emisores', 'facturacion_conexiones',
            'facturacion_referencias_contables', 'clientes',
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas',
        ];

        $forge = Database::forge($this->database);
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }
    }
}

final class FacturacionFakeArcaGateway implements ArcaGateway
{
    /** @var list<ComprobanteParaAutorizar> */
    public array $authorized = [];
    public string $mode = 'autorizado';
    public string $statusMode = 'pendiente';

    public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult
    {
        $this->authorized[] = $comprobante;

        if ($this->mode === 'sin-conexion') {
            throw new ArcaConfigurationException('La empresa no tiene configurada la conexion de facturacion electronica.');
        }

        if ($this->mode === 'caido') {
            throw new ArcaUnavailableException('No se pudo contactar el portal de facturacion.');
        }

        if ($this->mode === 'rechazado') {
            return new AutorizacionResult(
                false,
                null,
                null,
                '10016',
                'El comprobante no cumple con los requisitos.',
                AutorizacionResult::ESTADO_RECHAZADO,
                null,
                $comprobante->externalReference,
            );
        }

        return new AutorizacionResult(
            true,
            '74123456789012',
            new DateTimeImmutable('2026-12-21'),
            null,
            null,
            AutorizacionResult::ESTADO_AUTORIZADO,
            42,
            $comprobante->externalReference,
        );
    }

    public function statusByReference(int $companyId, string $externalReference): AutorizacionResult
    {
        if ($this->statusMode === 'autorizado') {
            return new AutorizacionResult(
                true,
                '74123456789013',
                new DateTimeImmutable('2026-12-21'),
                null,
                null,
                AutorizacionResult::ESTADO_AUTORIZADO,
                77,
                $externalReference,
            );
        }

        if ($this->statusMode === 'no_recibida') {
            return new AutorizacionResult(
                false,
                null,
                null,
                AutorizacionResult::CODIGO_NO_RECIBIDA,
                'El portal no tiene un comprobante con esa referencia.',
                AutorizacionResult::ESTADO_PENDIENTE,
                null,
                $externalReference,
            );
        }

        if ($this->statusMode === 'rechazado') {
            return new AutorizacionResult(
                false,
                null,
                null,
                '10016',
                'El comprobante no cumple con los requisitos.',
                AutorizacionResult::ESTADO_RECHAZADO,
                null,
                $externalReference,
            );
        }

        return new AutorizacionResult(
            false,
            null,
            null,
            null,
            'El portal todavía está procesando el comprobante.',
            AutorizacionResult::ESTADO_PENDIENTE,
            null,
            $externalReference,
        );
    }
}

/** Captura el payload que el controlador entrega a la vista, sin renderizar el bundle. */
final class FacturacionPayloadCapturingRenderer implements RendererInterface
{
    /** @var array<string,mixed> */
    public array $data = [];

    public function render(string $view, ?array $options = null, bool $saveData = false): string
    {
        return (string) json_encode($this->data);
    }

    public function renderString(string $view, ?array $options = null, bool $saveData = false): string
    {
        return $this->render($view, $options, $saveData);
    }

    public function setData(array $data = [], ?string $context = null): self
    {
        $this->data = $data;

        return $this;
    }

    public function setVar(string $name, $value = null, ?string $context = null): self
    {
        $this->data[$name] = $value;

        return $this;
    }

    public function resetData(): self
    {
        $this->data = [];

        return $this;
    }
}

/** PDF falso: el test HTTP verifica ruta, permiso, content type y scope. */
final class FacturacionExportParametersFakeReader implements ExportacionParametrosReader
{
    public function __construct(private readonly ?ParametrosExportacion $parametros)
    {
    }

    public function parameters(int $companyId): ParametrosExportacion
    {
        if ($this->parametros === null) {
            throw new ArcaConfigurationException('La empresa no tiene configurada la conexion de facturacion electronica.');
        }

        return $this->parametros;
    }
}

final class FacturacionPdfRendererFake implements ComprobantePdfRenderer
{
    /** @var array<string,mixed> */
    public array $recibidoComprobante = [];

    public function render(array $comprobante): string
    {
        $this->recibidoComprobante = $comprobante;

        return '%PDF-1.4 prueba';
    }
}

/** Detalle mínimo del viaje para probar el enriquecimiento de facturación en HTTP. */
final class FacturacionTripDetailFakeReadModel implements OperationalTripReadModel
{
    /** @param array<string,mixed> $detail */
    public function __construct(private readonly array $detail)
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
        return $this->detail;
    }
}
