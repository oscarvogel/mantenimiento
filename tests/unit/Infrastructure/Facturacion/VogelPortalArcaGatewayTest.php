<?php

declare(strict_types=1);

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteAsociado;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\ExportacionParaAutorizar;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Infrastructure\Facturacion\VogelPortalArcaGateway;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use PHPUnit\Framework\TestCase;

/**
 * Cliente HTTP falso: graba cada llamada y devuelve lo encolado. Ningun test
 * sale a la red.
 */
final class VogelPortalFakeHttpClient extends CURLRequest
{
    /** @var list<array{method:string, url:string, options:array<string, mixed>}> */
    public array $calls = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $postQueue = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $getQueue = [];

    public function __construct()
    {
        // No se llama al constructor del padre: el fake no usa cURL.
    }

    public function queuePost(ResponseInterface|Throwable $next): void
    {
        $this->postQueue[] = $next;
    }

    public function queueGet(ResponseInterface|Throwable $next): void
    {
        $this->getQueue[] = $next;
    }

    public function post(string $url, array $options = []): ResponseInterface
    {
        $this->calls[] = ['method' => 'POST', 'url' => $url, 'options' => $options];

        return $this->next($this->postQueue);
    }

    public function get(string $url, array $options = []): ResponseInterface
    {
        $this->calls[] = ['method' => 'GET', 'url' => $url, 'options' => $options];

        return $this->next($this->getQueue);
    }

    public function callCount(): int
    {
        return count($this->calls);
    }

    /**
     * @param  list<ResponseInterface|Throwable> $queue
     */
    private function next(array &$queue): ResponseInterface
    {
        $next = array_shift($queue);

        if ($next instanceof Throwable) {
            throw $next;
        }

        if ($next === null) {
            throw new LogicException('El fake HTTP no tiene una respuesta encolada.');
        }

        return $next;
    }
}

final class VogelPortalFakeConnectionStore implements FacturacionConnectionStore
{
    /** @param array<int, FacturacionConnection> $porEmpresa */
    public function __construct(private readonly array $porEmpresa)
    {
    }

    public function forCompany(int $companyId): ?FacturacionConnection
    {
        return $this->porEmpresa[$companyId] ?? null;
    }
}

/**
 * Contrato HTTP del gateway contra la API del portal: mapeo de respuestas,
 * body y headers enviados, y la disciplina de excepciones. Sin red.
 */
final class VogelPortalArcaGatewayTest extends TestCase
{
    private const API_KEY = 'sk-test-facturacion-no-es-real';

    public function testAutorizaYDevuelveNumeroCaeYVencimiento(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        // base_url con barra final: el gateway no debe duplicarla.
        $gateway = $this->gateway($http, baseUrl: 'https://portal.example.test/');

        $result = $gateway->authorize($this->comprobante([
            'moneda' => 'USD',
            'cotizacion' => '950.50',
            'impIva' => '210.00',
            'alicuotasIva' => [['id' => 5, 'baseImponible' => '1000.00', 'importe' => '210.00']],
            'tributos' => [[
                'id' => 1, 'descripcion' => 'IIBB', 'baseImponible' => '1000.00',
                'alicuota' => '3.50', 'importe' => '35.00',
            ]],
        ]));

        self::assertTrue($result->aprobado);
        self::assertSame(AutorizacionResult::ESTADO_AUTORIZADO, $result->estado);
        self::assertSame(123, $result->numero);
        self::assertSame('70400000000001', $result->cae);
        self::assertInstanceOf(DateTimeImmutable::class, $result->caeVencimiento);
        self::assertSame('2026-12-20', $result->caeVencimiento->format('Y-m-d'));
        self::assertSame('facturacion-test-0001', $result->referenciaExterna);

        self::assertSame(1, $http->callCount());
        $call = $http->calls[0];
        self::assertSame('POST', $call['method']);
        self::assertSame('https://portal.example.test/api/v1/facturacion/emitir', $call['url']);
        self::assertFalse($call['options']['http_errors']);
        self::assertSame(30, $call['options']['timeout']);
        self::assertSame(self::API_KEY, $call['options']['headers']['X-API-Key']);
        self::assertSame('facturacion-test-0001', $call['options']['headers']['Idempotency-Key']);
        self::assertSame('application/json', $call['options']['headers']['Content-Type']);

        $body = $call['options']['json'];
        self::assertSame('homologacion', $body['environment']);
        self::assertSame(1, $body['pto_vta']);
        self::assertSame(6, $body['cbte_tipo']);
        self::assertSame(1, $body['concepto']);
        self::assertSame(99, $body['doc_tipo']);
        self::assertSame('0', $body['doc_nro']);
        self::assertSame('20261210', $body['cbte_fch']);
        self::assertSame('USD', $body['mon_id'], 'Una moneda distinta de pesos viaja tal cual viene.');
        self::assertSame('950.50', $body['mon_cotiz']);
        self::assertSame('facturacion-test-0001', $body['external_reference']);
        self::assertSame('Cliente de prueba', $body['cliente']['nombre']);
        self::assertSame(4, $body['cliente']['condicion_iva_receptor_id'], 'La condicion de IVA del receptor viaja siempre.');
        self::assertSame('1210.00', $body['importes']['imp_total']);
        self::assertSame('1000.00', $body['importes']['imp_neto']);
        self::assertSame('210.00', $body['importes']['imp_iva']);
        self::assertSame('0.00', $body['importes']['imp_tot_conc']);
        self::assertSame([['id' => 5, 'base_imp' => '1000.00', 'importe' => '210.00']], $body['iva']);
        self::assertSame(
            [['id' => 1, 'desc' => 'IIBB', 'base_imp' => '1000.00', 'alic' => '3.50', 'importe' => '35.00']],
            $body['tributos'],
        );
        self::assertArrayNotHasKey('CbtesAsoc', $body, 'Sin asociados no viaja CbtesAsoc.');
        self::assertStringNotContainsString(
            self::API_KEY,
            (string) json_encode($body),
            'La API key viaja en el header, nunca en el body.',
        );
    }

    /**
     * @dataProvider tiposC
     */
    public function testComprobantesClaseCNoEnvianElObjetoIva(int $tipoComprobante): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $this->gateway($http)->authorize($this->comprobante([
            'tipoComprobante' => $tipoComprobante,
            'impTotal' => '100.00',
            'impNeto' => '100.00',
            'alicuotasIva' => [['id' => 3, 'baseImponible' => '100.00', 'importe' => '0.00']],
        ]));

        $body = $http->calls[0]['options']['json'];
        self::assertSame($tipoComprobante, $body['cbte_tipo']);
        self::assertSame([], $body['iva'], 'ARCA rechaza el objeto Iva en comprobantes clase C (error 10071).');
        self::assertSame('0.00', $body['importes']['imp_iva']);
    }

    /** @return iterable<string, array{0: int}> */
    public static function tiposC(): iterable
    {
        yield 'factura C' => [11];
        yield 'nota de debito C' => [12];
        yield 'nota de credito C' => [13];
    }

    public function testConceptoDosEnviaLasTresFechasDeServicioEnFormatoYmd(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $this->gateway($http)->authorize($this->comprobante([
            'concepto' => 2,
            'fechaServicioDesde' => new DateTimeImmutable('2026-12-01'),
            'fechaServicioHasta' => new DateTimeImmutable('2026-12-31'),
            'fechaVencimientoPago' => new DateTimeImmutable('2027-01-15'),
        ]));

        $body = $http->calls[0]['options']['json'];
        self::assertSame(2, $body['concepto']);
        self::assertSame('20261201', $body['fch_serv_desde']);
        self::assertSame('20261231', $body['fch_serv_hasta']);
        self::assertSame('20270115', $body['fch_vto_pago']);
    }

    public function testConceptoUnoNoEnviaFechasDeServicioAunqueVenganCargadas(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $this->gateway($http)->authorize($this->comprobante([
            'concepto' => 1,
            'fechaServicioDesde' => new DateTimeImmutable('2026-12-01'),
            'fechaServicioHasta' => new DateTimeImmutable('2026-12-31'),
            'fechaVencimientoPago' => new DateTimeImmutable('2027-01-15'),
        ]));

        $body = $http->calls[0]['options']['json'];
        self::assertArrayNotHasKey('fch_serv_desde', $body);
        self::assertArrayNotHasKey('fch_serv_hasta', $body);
        self::assertArrayNotHasKey('fch_vto_pago', $body);
    }

    public function testNotaDeCreditoIncluyeCbtesAsoc(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $this->gateway($http)->authorize($this->comprobante([
            'tipoComprobante' => 3,
            'comprobantesAsociados' => [
                new ComprobanteAsociado(6, 1, 55, '20123456786', new DateTimeImmutable('2026-12-01')),
            ],
        ]));

        $body = $http->calls[0]['options']['json'];

        self::assertSame(
            [['Tipo' => 6, 'PtoVta' => 1, 'Nro' => 55, 'Cuit' => '20123456786', 'CbteFch' => '20261201']],
            $body['CbtesAsoc'],
        );
    }

    public function test422DevuelveRechazadoConCodigoMensajeYObservacionesSinLanzar(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(422, [
            'ok' => false,
            'status' => 'rechazada',
            'error_code' => '10016',
            'error_message' => 'El comprobante fue rechazado por ARCA',
            'observaciones' => [['codigo' => '10016', 'mensaje' => 'La fecha del comprobante es invalida']],
        ]));

        $result = $this->gateway($http)->authorize($this->comprobante());

        self::assertFalse($result->aprobado);
        self::assertTrue($result->rechazado());
        self::assertSame(AutorizacionResult::ESTADO_RECHAZADO, $result->estado);
        self::assertSame('10016', $result->codigo);
        self::assertSame('El comprobante fue rechazado por ARCA', $result->mensaje);
        self::assertNotEmpty($result->observaciones);
        self::assertStringContainsString('La fecha del comprobante es invalida', $result->observaciones[0]);
        self::assertNull($result->cae);
        self::assertNull($result->numero);
    }

    public function test409DevuelvePendiente(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(409, ['ok' => false, 'error_code' => 'pendiente']));

        $result = $this->gateway($http)->authorize($this->comprobante());

        self::assertTrue($result->pendiente());
        self::assertFalse($result->rechazado());
        self::assertSame(AutorizacionResult::ESTADO_PENDIENTE, $result->estado);
    }

    /**
     * @dataProvider erroresDeConfiguracion
     */
    public function test400401Y403LanzanConfiguracionEnLenguajeHumano(int $status, string $mensajeEsperado): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response($status, ['ok' => false, 'error_message' => 'detalle tecnico del portal']));

        try {
            $this->gateway($http)->authorize($this->comprobante());
            self::fail('HTTP ' . $status . ' debia lanzar ArcaConfigurationException.');
        } catch (ArcaConfigurationException $exception) {
            self::assertStringContainsString($mensajeEsperado, $exception->getMessage());
            self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function erroresDeConfiguracion(): iterable
    {
        yield '400' => [400, 'datos invalidos'];
        yield '401' => [401, 'La clave de facturacion de la empresa fue rechazada por el portal.'];
        yield '403' => [403, 'no tiene permiso'];
    }

    public function test503LanzaNoDisponible(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(503, ['ok' => false, 'error_message' => 'ARCA no responde']));

        $this->assertUnavailable(fn () => $this->gateway($http)->authorize($this->comprobante()));
    }

    public function testTimeoutLanzaNoDisponible(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost(new RuntimeException('cURL error 28: timeout'));

        $this->assertUnavailable(fn () => $this->gateway($http)->authorize($this->comprobante()));
    }

    public function testJsonInvalidoLanzaNoDisponible(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, 'esto no es json'));

        $this->assertUnavailable(fn () => $this->gateway($http)->authorize($this->comprobante()));
    }

    /**
     * Un 200 con `ok: false` no es una caida: el portal responde asi cuando
     * la referencia ya existe con estado definitivo. Se mapea por
     * `body.status`, igual que en `statusByReference()`.
     */
    public function test200ConOkFalseYRechazadaDevuelveRechazado(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, [
            'ok' => false,
            'status' => 'rechazada',
            'error_code' => '10016',
            'error_message' => 'El comprobante fue rechazado por ARCA',
        ]));

        $result = $this->gateway($http)->authorize($this->comprobante());

        self::assertFalse($result->aprobado);
        self::assertTrue($result->rechazado());
        self::assertFalse($result->error());
        self::assertSame(AutorizacionResult::ESTADO_RECHAZADO, $result->estado);
        self::assertSame('10016', $result->codigo);
        self::assertSame('El comprobante fue rechazado por ARCA', $result->mensaje);
        self::assertNull($result->cae);
        self::assertNull($result->numero);
    }

    public function test200ConOkFalseYErrorDevuelveError(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, [
            'ok' => false,
            'status' => 'error',
            'error_code' => 'AFIP_NO_DISPONIBLE',
            'error_message' => 'ARCA no respondio al portal.',
        ]));

        $result = $this->gateway($http)->authorize($this->comprobante());

        self::assertFalse($result->aprobado);
        self::assertTrue($result->error());
        self::assertFalse($result->rechazado());
        self::assertSame(AutorizacionResult::ESTADO_ERROR, $result->estado);
        self::assertSame('AFIP_NO_DISPONIBLE', $result->codigo);
        self::assertSame('ARCA no respondio al portal.', $result->mensaje);
        self::assertNull($result->cae);
        self::assertNull($result->numero);
    }

    /**
     * @dataProvider respuestas200NoAutorizadas
     *
     * @param array<string, mixed> $body
     */
    public function test200SinCaeONumeroNoEsAutorizado(array $body): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $body));

        $this->assertUnavailable(fn () => $this->gateway($http)->authorize($this->comprobante()));
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function respuestas200NoAutorizadas(): iterable
    {
        yield 'sin cae' => [['ok' => true, 'status' => 'autorizada', 'cbte_nro' => 123]];
        yield 'sin numero' => [['ok' => true, 'status' => 'autorizada', 'cae' => '70400000000001']];
        yield 'sin status' => [['ok' => true, 'cae' => '70400000000001', 'cbte_nro' => 123]];
        yield 'status desconocido' => [['ok' => true, 'status' => 'otro', 'cae' => '70400000000001', 'cbte_nro' => 123]];
    }

    public function testVencimientoDeCaeInvalidoLanzaNoDisponible(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $body = $this->autorizada();
        $body['cae_vencimiento'] = '20/12/2026';
        $http->queuePost($this->response(200, $body));

        $this->assertUnavailable(fn () => $this->gateway($http)->authorize($this->comprobante()));
    }

    public function testSinConexionLanzaConfiguracionSinHacerNingunaLlamada(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $gateway = new VogelPortalArcaGateway(new VogelPortalFakeConnectionStore([]), $http);

        try {
            $gateway->authorize($this->comprobante());
            self::fail('Sin conexion activa debia lanzar ArcaConfigurationException.');
        } catch (ArcaConfigurationException) {
            // Esperado.
        }

        self::assertSame(0, $http->callCount(), 'Sin conexion no se hace ninguna llamada HTTP.');
    }

    public function testLaConexionDeOtraEmpresaNoSeUsa(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $gateway = $this->gateway($http, companyId: 7);

        try {
            $gateway->authorize($this->comprobante(['companyId' => 8]));
            self::fail('La conexion de la empresa 7 no puede usarse para la 8.');
        } catch (ArcaConfigurationException) {
            // Esperado.
        }

        self::assertSame(0, $http->callCount());
    }

    public function testStatusByReferenceAutorizada(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(200, $this->autorizada()));

        $result = $this->gateway($http)->statusByReference(7, 'facturacion-test-0001');

        self::assertSame(AutorizacionResult::ESTADO_AUTORIZADO, $result->estado);
        self::assertSame(123, $result->numero);
        self::assertSame('70400000000001', $result->cae);
        self::assertSame('GET', $http->calls[0]['method']);
        self::assertSame(
            'https://portal.example.test/api/v1/facturacion/por-referencia/facturacion-test-0001',
            $http->calls[0]['url'],
        );
        self::assertSame(self::API_KEY, $http->calls[0]['options']['headers']['X-API-Key']);
    }

    public function testStatusByReferenceRechazadaYPendiente(): void
    {
        $httpRechazo = new VogelPortalFakeHttpClient();
        $httpRechazo->queueGet($this->response(200, [
            'ok' => false, 'status' => 'rechazada', 'error_code' => '10016',
            'error_message' => 'Rechazado al consultar',
        ]));

        $rechazado = $this->gateway($httpRechazo)->statusByReference(7, 'facturacion-test-0001');
        self::assertSame(AutorizacionResult::ESTADO_RECHAZADO, $rechazado->estado);
        self::assertSame('10016', $rechazado->codigo);

        $httpPendiente = new VogelPortalFakeHttpClient();
        $httpPendiente->queueGet($this->response(200, ['ok' => true, 'status' => 'pendiente']));

        $pendiente = $this->gateway($httpPendiente)->statusByReference(7, 'facturacion-test-0001');
        self::assertTrue($pendiente->pendiente());
    }

    public function testStatusByReferenceEnProcesoDevuelvePendienteConMensajePorDefecto(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(200, ['ok' => false, 'status' => 'en_proceso']));

        $result = $this->gateway($http)->statusByReference(7, 'facturacion-test-0001');

        self::assertFalse($result->aprobado);
        self::assertTrue($result->pendiente());
        self::assertSame(AutorizacionResult::ESTADO_PENDIENTE, $result->estado);
        self::assertSame(
            'El portal todavia esta procesando el comprobante de esta referencia.',
            $result->mensaje,
        );
    }

    public function testStatusByReferenceErrorDevuelveError(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(200, [
            'ok' => false,
            'status' => 'error',
            'error_code' => 'AFIP_NO_DISPONIBLE',
            'error_message' => 'Fallo interno',
        ]));

        $result = $this->gateway($http)->statusByReference(7, 'facturacion-test-0001');

        self::assertTrue($result->error());
        self::assertFalse($result->rechazado());
        self::assertFalse($result->aprobado);
        self::assertSame(AutorizacionResult::ESTADO_ERROR, $result->estado);
        self::assertSame('AFIP_NO_DISPONIBLE', $result->codigo);
        self::assertSame('Fallo interno', $result->mensaje);
        self::assertNull($result->cae);
        self::assertNull($result->numero);
    }

    /**
     * El contrato del portal solo permite tratar un 404 como "no recibida"
     * cuando trae detail.status = no_recibida. Antes se aceptaba cualquier
     * 404 como pendiente, lo que podía ocultar una URL o un proxy mal
     * configurado y liberar un tramo que ARCA sí había recibido.
     */
    public function testStatusByReference404ConNoRecibidaDevuelvePendienteNoRecibida(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(404, [
            'ok' => false,
            'detail' => ['status' => 'no_recibida'],
        ]));

        $result = $this->gateway($http)->statusByReference(7, 'ref con espacios');

        self::assertTrue($result->pendiente());
        self::assertSame(AutorizacionResult::CODIGO_NO_RECIBIDA, $result->codigo);
        self::assertSame('El portal no tiene un comprobante con esa referencia.', $result->mensaje);
        self::assertSame('ref con espacios', $result->referenciaExterna);
        self::assertStringContainsString('ref%20con%20espacios', $http->calls[0]['url']);
    }

    public function testStatusByReference404AjenoAlContratoLanzaNoDisponible(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(404, ['ok' => false, 'error_code' => 'no_encontrada']));

        $this->assertUnavailable(fn () => $this->gateway($http)->statusByReference(7, 'facturacion-test-0001'));

        $httpPost = new VogelPortalFakeHttpClient();
        $httpPost->queuePost($this->response(404, ['ok' => false, 'error_code' => 'no_encontrada']));

        $this->assertUnavailable(fn () => $this->gateway($httpPost)->authorize($this->comprobante()));
    }

    public function testAuthorize404ConNoRecibidaDevuelvePendienteNoRecibida(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(404, [
            'ok' => false,
            'detail' => ['status' => 'no_recibida'],
        ]));

        $result = $this->gateway($http)->authorize($this->comprobante());

        self::assertTrue($result->pendiente());
        self::assertSame(AutorizacionResult::CODIGO_NO_RECIBIDA, $result->codigo);
    }

    public function testErrorConNumeroReservadoEsPendienteInciertaEnEmisionYConsulta(): void
    {
        $body = [
            'ok' => false,
            'status' => 'error',
            'error_code' => 'TIMEOUT_WSFE',
            'error_message' => 'ARCA no respondio pero reservo numero.',
            'cbte_nro' => 123,
        ];

        $httpEmision = new VogelPortalFakeHttpClient();
        $httpEmision->queuePost($this->response(200, $body));

        $emision = $this->gateway($httpEmision)->authorize($this->comprobante());

        self::assertTrue($emision->pendiente());
        self::assertFalse($emision->error());
        self::assertSame(AutorizacionResult::ESTADO_PENDIENTE, $emision->estado);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_INCIERTA, $emision->codigo);
        self::assertNull($emision->numero);

        $httpConsulta = new VogelPortalFakeHttpClient();
        $httpConsulta->queueGet($this->response(200, $body));

        $consulta = $this->gateway($httpConsulta)->statusByReference(7, 'facturacion-test-0001');

        self::assertTrue($consulta->pendiente());
        self::assertFalse($consulta->error());
        self::assertSame(AutorizacionResult::CODIGO_EMISION_INCIERTA, $consulta->codigo);
    }

    public function test409ConservaCodigoYNormalizaEmisionEstadoIncierto(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(409, [
            'ok' => false,
            'error_code' => 'EMISION_ESTADO_INCIERTO',
        ]));
        $http->queueGet($this->response(409, [
            'ok' => false,
            'error_code' => 'EMISION_EN_PROCESO',
        ]));

        $gateway = $this->gateway($http);

        $incierta = $gateway->authorize($this->comprobante());
        self::assertTrue($incierta->pendiente());
        self::assertSame(AutorizacionResult::CODIGO_EMISION_INCIERTA, $incierta->codigo);
        self::assertLessThanOrEqual(20, mb_strlen((string) $incierta->codigo));

        $enProceso = $gateway->statusByReference(7, 'facturacion-test-0001');
        self::assertTrue($enProceso->pendiente());
        self::assertSame(AutorizacionResult::CODIGO_EMISION_EN_PROCESO, $enProceso->codigo);
    }

    public function testStatusByReferenceConAmbienteDistintoLanzaConfiguracion(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(200, [
            'ok' => true,
            'status' => 'autorizada',
            'cbte_nro' => 123,
            'cae' => '70400000000001',
            'cae_vencimiento' => '20261220',
            'environment' => 'produccion',
        ]));

        try {
            $this->gateway($http)->statusByReference(7, 'facturacion-test-0001');
            self::fail('El ambiente distinto debia lanzar ArcaConfigurationException.');
        } catch (ArcaConfigurationException $exception) {
            self::assertStringContainsString('ambiente', $exception->getMessage());
            self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }
    }

    public function testStatusByReferenceSinConexionNoLlamaHttp(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $gateway = new VogelPortalArcaGateway(new VogelPortalFakeConnectionStore([]), $http);

        try {
            $gateway->statusByReference(7, 'facturacion-test-0001');
            self::fail('Sin conexion debia lanzar ArcaConfigurationException.');
        } catch (ArcaConfigurationException) {
            // Esperado.
        }

        self::assertSame(0, $http->callCount());
    }

    public function testFacturaEEnviaElBloqueExportacionItemsYObjetosVaciosSinFechasDeServicio(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $comprobante = $this->comprobante([
            'tipoComprobante' => 19,
            'concepto' => 2,
            'clienteNombre' => 'Exportadora Sur SRL',
            'condicionIvaReceptorId' => 9,
            'moneda' => 'DOL',
            'cotizacion' => '1191.7390',
            'impNeto' => '90.00',
            'impTotal' => '90.00',
            'impIva' => '0.00',
            'alicuotasIva' => [],
            'fechaServicioDesde' => new DateTimeImmutable('2026-12-01'),
            'fechaServicioHasta' => new DateTimeImmutable('2026-12-31'),
            'fechaVencimientoPago' => new DateTimeImmutable('2027-01-15'),
            'exportacion' => new ExportacionParaAutorizar(
                tipoExpo: 1,
                dstCmp: 200,
                domicilioCliente: 'Avda. Mariscal López 1234',
                cuitPaisCliente: '800123456',
                idImpositivo: 'PY-800123456',
                formaPago: '1',
                incoterms: 'FOB',
                incotermsDs: 'Puerto de Asunción',
                idiomaCbte: 1,
                fechaPago: null,
                permisoExistente: 'N',
                items: [
                    [
                        'descripcion' => 'Servicio exportado',
                        'cantidad' => '1.0000',
                        'precioUnitario' => '100.0000',
                        'umed' => 1,
                        'codigo' => 'COD-1',
                        'bonificacion' => '10.00',
                    ],
                    [
                        'descripcion' => 'Sin código',
                        'cantidad' => '2.0000',
                        'precioUnitario' => '50.0000',
                        'umed' => 2,
                        'codigo' => null,
                        'bonificacion' => '0.00',
                    ],
                ],
            ),
        ]);

        $this->gateway($http)->authorize($comprobante);

        $body = $http->calls[0]['options']['json'];
        self::assertSame(19, $body['cbte_tipo']);
        self::assertSame('DOL', $body['mon_id']);
        self::assertSame('1191.7390', $body['mon_cotiz']);
        self::assertSame([], $body['iva']);
        self::assertSame([], $body['tributos']);
        self::assertSame('0.00', $body['importes']['imp_iva']);
        self::assertArrayNotHasKey('fch_serv_desde', $body);
        self::assertArrayNotHasKey('fch_serv_hasta', $body);
        self::assertArrayNotHasKey('fch_vto_pago', $body);

        $exportacion = $body['exportacion'];
        self::assertSame(1, $exportacion['tipo_expo']);
        self::assertSame(200, $exportacion['dst_cmp']);
        self::assertSame('Avda. Mariscal López 1234', $exportacion['domicilio_cliente']);
        self::assertSame('800123456', $exportacion['cuit_pais_cliente']);
        self::assertSame('PY-800123456', $exportacion['id_impositivo']);
        self::assertSame('1', $exportacion['forma_pago']);
        self::assertSame('FOB', $exportacion['incoterms']);
        self::assertSame('Puerto de Asunción', $exportacion['incoterms_ds']);
        self::assertSame(1, $exportacion['idioma_cbte']);
        self::assertArrayNotHasKey('fecha_pago', $exportacion);
        self::assertSame('N', $exportacion['permiso_existente']);
        self::assertCount(2, $exportacion['items']);
        self::assertSame([
            'descripcion' => 'Servicio exportado',
            'cantidad' => '1.0000',
            'precio_unitario' => '100.0000',
            'umed' => 1,
            'codigo' => 'COD-1',
            'bonificacion' => '10.00',
        ], $exportacion['items'][0]);
        self::assertArrayNotHasKey('codigo', $exportacion['items'][1]);
    }

    public function testFacturaEServiciosEnviaFechaPagoYPermisoVacio(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queuePost($this->response(200, $this->autorizada()));

        $this->gateway($http)->authorize($this->comprobante([
            'tipoComprobante' => 19,
            'condicionIvaReceptorId' => 9,
            'moneda' => 'DOL',
            'cotizacion' => '1191.7390',
            'impNeto' => '100.00',
            'impTotal' => '100.00',
            'impIva' => '0.00',
            'exportacion' => new ExportacionParaAutorizar(
                tipoExpo: 2,
                dstCmp: 200,
                domicilioCliente: 'Asunción',
                cuitPaisCliente: null,
                idImpositivo: 'PY-1',
                formaPago: '2',
                incoterms: null,
                incotermsDs: null,
                idiomaCbte: 2,
                fechaPago: '20261220',
                permisoExistente: '',
                items: [[
                    'descripcion' => 'Servicio',
                    'cantidad' => '1.0000',
                    'precioUnitario' => '100.0000',
                    'umed' => 1,
                    'codigo' => null,
                    'bonificacion' => '0.00',
                ]],
            ),
        ]));

        $exportacion = $http->calls[0]['options']['json']['exportacion'];
        self::assertSame(2, $exportacion['tipo_expo']);
        self::assertSame('20261220', $exportacion['fecha_pago']);
        self::assertSame('', $exportacion['permiso_existente']);
        self::assertArrayNotHasKey('cuit_pais_cliente', $exportacion);
        self::assertArrayNotHasKey('incoterms', $exportacion);
        self::assertArrayNotHasKey('incoterms_ds', $exportacion);
    }

    public function testParametersDevuelveLosCatalogosYLaCotizacionDelDolar(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $http->queueGet($this->response(200, [
            'countries' => [['codigo' => '200', 'descripcion' => 'Paraguay']],
            'units' => [['codigo' => '1', 'descripcion' => 'Unidades']],
            'incoterms' => [['codigo' => 'FOB', 'descripcion' => 'Free On Board']],
            'languages' => [['codigo' => '1', 'descripcion' => 'Español']],
            'dol_quotation' => '1191.7390',
        ]));

        $parametros = $this->gateway($http)->parameters(7);

        self::assertSame([['codigo' => '200', 'descripcion' => 'Paraguay']], $parametros->countries);
        self::assertSame([['codigo' => '1', 'descripcion' => 'Unidades']], $parametros->units);
        self::assertSame([['codigo' => 'FOB', 'descripcion' => 'Free On Board']], $parametros->incoterms);
        self::assertSame([['codigo' => '1', 'descripcion' => 'Español']], $parametros->languages);
        self::assertSame('1191.7390', $parametros->dolQuotation);

        $call = $http->calls[0];
        self::assertSame('GET', $call['method']);
        self::assertSame(
            'https://portal.example.test/api/v1/facturacion/exportacion/parametros?environment=homologacion',
            $call['url'],
        );
        self::assertSame(self::API_KEY, $call['options']['headers']['X-API-Key']);
        self::assertSame('application/json', $call['options']['headers']['Accept']);
        self::assertSame(30, $call['options']['timeout']);
        self::assertStringNotContainsString(self::API_KEY, $call['url']);
        self::assertArrayNotHasKey('json', $call['options']);
    }

    public function testParametersMapeaErroresDeConfiguracionYDisponibilidadSinFiltrarLaClave(): void
    {
        foreach ([
            400 => ['datos invalidos', ArcaConfigurationException::class],
            401 => ['La clave de facturacion de la empresa fue rechazada por el portal.', ArcaConfigurationException::class],
            403 => ['no tiene permiso', ArcaConfigurationException::class],
            422 => ['parametros de exportacion', ArcaUnavailableException::class],
            503 => ['ARCA', ArcaUnavailableException::class],
        ] as $status => [$mensaje, $clase]) {
            $http = new VogelPortalFakeHttpClient();
            $http->queueGet($this->response($status, [
                'error_message' => 'detalle ' . self::API_KEY,
            ]));

            try {
                $this->gateway($http)->parameters(7);
                self::fail('HTTP ' . $status . ' debia lanzar ' . $clase . '.');
            } catch (Throwable $exception) {
                self::assertInstanceOf($clase, $exception);
                self::assertStringContainsString($mensaje, $exception->getMessage());
                self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
            }
        }

        $http = new VogelPortalFakeHttpClient();
        $http->queueGet(new RuntimeException('cURL error con ' . self::API_KEY));

        try {
            $this->gateway($http)->parameters(7);
            self::fail('El transporte caido debia lanzar ArcaUnavailableException.');
        } catch (ArcaUnavailableException $exception) {
            self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
            self::assertStringContainsString('***', $exception->getMessage());
        }

        $invalido = new VogelPortalFakeHttpClient();
        $invalido->queueGet($this->response(200, ['countries' => []]));

        try {
            $this->gateway($invalido)->parameters(7);
            self::fail('Una respuesta incompleta debia lanzar ArcaUnavailableException.');
        } catch (ArcaUnavailableException $exception) {
            self::assertStringContainsString('ilegibles', $exception->getMessage());
        }
    }

    public function testParametersSinConexionNoLlamaHttp(): void
    {
        $http = new VogelPortalFakeHttpClient();
        $gateway = new VogelPortalArcaGateway(new VogelPortalFakeConnectionStore([]), $http);

        try {
            $gateway->parameters(7);
            self::fail('Sin conexion debia lanzar ArcaConfigurationException.');
        } catch (ArcaConfigurationException) {
            // Esperado.
        }

        self::assertSame(0, $http->callCount());
    }

    private function gateway(VogelPortalFakeHttpClient $http, int $companyId = 7, string $baseUrl = 'https://portal.example.test'): VogelPortalArcaGateway
    {
        $connection = new FacturacionConnection($baseUrl, 'homologacion', self::API_KEY, 30);

        return new VogelPortalArcaGateway(new VogelPortalFakeConnectionStore([$companyId => $connection]), $http);
    }

    /** @return array<string, mixed> */
    private function autorizada(): array
    {
        return [
            'ok' => true,
            'status' => 'autorizada',
            'invoice_id' => 99,
            'cbte_nro' => 123,
            'cae' => '70400000000001',
            'cae_vencimiento' => '20261220',
            'external_reference' => 'facturacion-test-0001',
        ];
    }

    /**
     * @param  array<string, mixed>|string $body
     */
    private function response(int $statusCode, array|string $body): ResponseInterface
    {
        $response = new Response(config('App'));
        $response->setStatusCode($statusCode);
        $response->setBody(is_string($body) ? $body : (string) json_encode($body));

        return $response;
    }

    private function assertUnavailable(callable $operation): void
    {
        try {
            $operation();
            self::fail('Debia lanzar ArcaUnavailableException.');
        } catch (ArcaUnavailableException $exception) {
            self::assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed> $overrides
     */
    private function comprobante(array $overrides = []): ComprobanteParaAutorizar
    {
        $defaults = [
            'companyId' => 7,
            'tipoComprobante' => 6,
            'puntoVenta' => 1,
            'fecha' => new DateTimeImmutable('2026-12-10'),
            'externalReference' => 'facturacion-test-0001',
            'clienteNombre' => 'Cliente de prueba',
            'condicionIvaReceptorId' => 4,
            'impTotal' => '1210.00',
            'impNeto' => '1000.00',
        ];

        return new ComprobanteParaAutorizar(...array_merge($defaults, $overrides));
    }
}
