<?php

declare(strict_types=1);

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Facturacion\ResultadoParametrosPortal;
use App\Application\Facturacion\ResultadoVerificacionPortal;
use App\Infrastructure\Facturacion\VogelPortalArcaGateway;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use PHPUnit\Framework\TestCase;

/**
 * Cliente HTTP falso del diagnóstico: graba llamadas GET y no admite POST.
 * Ningún test sale a la red ni puede emitir un comprobante.
 */
final class VogelPortalDiagnosticoFakeHttpClient extends CURLRequest
{
    /** @var list<array{method:string, url:string, options:array<string, mixed>}> */
    public array $calls = [];

    /** @var list<ResponseInterface|Throwable> */
    private array $getQueue = [];

    public function __construct()
    {
        // No se llama al constructor del padre: el fake no usa cURL.
    }

    public function queueGet(ResponseInterface|Throwable $next): void
    {
        $this->getQueue[] = $next;
    }

    public function get(string $url, array $options = []): ResponseInterface
    {
        $this->calls[] = ['method' => 'GET', 'url' => $url, 'options' => $options];

        if ($this->getQueue === []) {
            throw new LogicException('El fake HTTP no tiene una respuesta encolada.');
        }

        $next = array_shift($this->getQueue);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    public function post(string $url, array $options = []): ResponseInterface
    {
        throw new LogicException('La prueba de conexión no debe emitir ni hacer POST.');
    }
}

final class VogelPortalDiagnosticoFakeStore implements FacturacionConnectionStore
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
 * Contrato HTTP del diagnóstico remoto contra el Portal Vogel, sin red:
 * interpretación de cada respuesta, saneado de la clave, timeout acotado y
 * solo lecturas GET (nunca /emitir).
 */
final class VogelPortalDiagnosticoTest extends TestCase
{
    private const API_KEY = 'sk-diagnostico-no-es-real';

    public function testReferenciaInexistenteCon404NoRecibidaEsClaveValida(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(404, ['detail' => ['status' => 'no_recibida']]));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc123');

        self::assertSame(ResultadoVerificacionPortal::CLAVE_VALIDA, $resultado->estado);
        self::assertSame('', $resultado->detalle);

        self::assertCount(1, $http->calls);
        $call = $http->calls[0];
        self::assertSame('GET', $call['method']);
        self::assertSame(
            'https://portal.example.test/api/v1/facturacion/por-referencia/prueba-conexion-abc123',
            $call['url'],
        );
        self::assertStringNotContainsString('/emitir', $call['url']);
        self::assertSame(15, $call['options']['timeout'], 'Timeout configurado de 30 se acota a 15.');
        self::assertSame(self::API_KEY, $call['options']['headers']['X-API-Key']);
        self::assertSame('application/json', $call['options']['headers']['Accept']);
        self::assertArrayNotHasKey('json', $call['options']);
    }

    public function testTimeoutMenorAlMaximoSeRespeta(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(404, ['detail' => ['status' => 'no_recibida']]));

        $this->gateway($http, timeout: 5)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(5, $http->calls[0]['options']['timeout']);
    }

    public function test401ConDetalleEsClaveRechazadaYSaneaLaClave(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(401, [
            'detail' => 'La clave ' . self::API_KEY . ' está vencida',
        ]));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(ResultadoVerificacionPortal::CLAVE_RECHAZADA, $resultado->estado);
        self::assertStringContainsString('vencida', $resultado->detalle);
        self::assertStringContainsString('***', $resultado->detalle);
        self::assertStringNotContainsString(self::API_KEY, $resultado->detalle);
    }

    public function test401ConDetalleEnObjetoConservaElMotivoDelPortal(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(401, [
            'detail' => ['status' => 'inactiva', 'message' => 'La clave está inactiva'],
        ]));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(ResultadoVerificacionPortal::CLAVE_RECHAZADA, $resultado->estado);
        self::assertStringContainsString('La clave está inactiva', $resultado->detalle);
    }

    public function test200ConHtmlNoSeInformaComoConexionCorrecta(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(200, '<!DOCTYPE html><html><body>Portal equivocado</body></html>'));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(ResultadoVerificacionPortal::URL_INVALIDA, $resultado->estado);
        self::assertNotSame(ResultadoVerificacionPortal::CLAVE_VALIDA, $resultado->estado);
    }

    public function test404DeProxySinNoRecibidaEsUrlInvalida(): void
    {
        foreach ([
            $this->response(404, ['detail' => 'Not Found']),
            $this->response(404, ['detail' => ['status' => 'otro_estado']]),
            $this->response(404, '<html>Not found</html>'),
            $this->response(401, '<html>No autorizado</html>'),
        ] as $respuesta) {
            $http = new VogelPortalDiagnosticoFakeHttpClient();
            $http->queueGet($respuesta);

            $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

            self::assertSame(ResultadoVerificacionPortal::URL_INVALIDA, $resultado->estado);
        }
    }

    public function test5xxEsPortalConErrorYSaneaElDetalle(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(503, [
            'error_message' => 'Portal caído con clave ' . self::API_KEY,
        ]));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(ResultadoVerificacionPortal::ERROR_PORTAL, $resultado->estado);
        self::assertStringContainsString('HTTP 503', $resultado->detalle);
        self::assertStringContainsString('***', $resultado->detalle);
        self::assertStringNotContainsString(self::API_KEY, $resultado->detalle);
    }

    public function testSinRespuestaEsDistintoDeErrorDelPortalYSaneaLaClave(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet(new RuntimeException('cURL error 28: timeout con ' . self::API_KEY));

        $resultado = $this->gateway($http)->verificarReferencia(7, 'prueba-conexion-abc');

        self::assertSame(ResultadoVerificacionPortal::SIN_RESPUESTA, $resultado->estado);
        self::assertStringContainsString('cURL error 28', $resultado->detalle);
        self::assertStringNotContainsString(self::API_KEY, $resultado->detalle);
    }

    public function testParametrosOkDevuelveElCuitYRespetaAmbienteYTiempoMaximo(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(200, [
            'countries' => [['codigo' => '200', 'descripcion' => 'Paraguay']],
            'units' => [['codigo' => '1', 'descripcion' => 'Unidades']],
            'incoterms' => [['codigo' => 'FOB', 'descripcion' => 'Free On Board']],
            'languages' => [['codigo' => '1', 'descripcion' => 'Español']],
            'dol_quotation' => '1191.7390',
            'cuit' => '20-23347203-5',
        ]));

        $resultado = $this->gateway($http, ambiente: 'produccion')->parametrosExportacion(7);

        self::assertSame(ResultadoParametrosPortal::OK, $resultado->estado);
        self::assertSame('20233472035', $resultado->cuitDevuelto);
        self::assertCount(1, $http->calls);
        $call = $http->calls[0];
        self::assertSame('GET', $call['method']);
        self::assertSame(
            'https://portal.example.test/api/v1/facturacion/exportacion/parametros?environment=produccion',
            $call['url'],
        );
        self::assertStringNotContainsString('/emitir', $call['url']);
        self::assertSame(15, $call['options']['timeout']);
        self::assertSame(self::API_KEY, $call['options']['headers']['X-API-Key']);
        self::assertArrayNotHasKey('json', $call['options']);
    }

    public function testCuitDelCertificadoSoloSeTomaDelPrimerNivelYConOnceDigitos(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response(200, [
            'countries' => [['codigo' => '200', 'descripcion' => 'Paraguay', 'cuit' => '20123456789']],
            'units' => [],
            'incoterms' => [],
            'languages' => [],
            'dol_quotation' => '1191.7390',
            'certificado' => ['cuit' => '20-23347203-5'],
        ]));
        $soloEnPais = $this->gateway($http)->parametrosExportacion(7);
        self::assertSame(ResultadoParametrosPortal::OK, $soloEnPais->estado);
        self::assertNull($soloEnPais->cuitDevuelto, 'No usa un CUIT anidado dentro de un país.');

        $http2 = new VogelPortalDiagnosticoFakeHttpClient();
        $http2->queueGet($this->response(200, [
            'countries' => [],
            'units' => [],
            'incoterms' => [],
            'languages' => [],
            'dol_quotation' => '1191.7390',
            'cuit' => '20-233',
        ]));
        $invalido = $this->gateway($http2)->parametrosExportacion(7);
        self::assertSame(ResultadoParametrosPortal::OK, $invalido->estado);
        self::assertNull($invalido->cuitDevuelto, 'Un CUIT de primer nivel que no tiene 11 dígitos no se informa.');
    }

    public function testParametros200ConHtmlOIncompletoEsUrlInvalida(): void
    {
        foreach ([
            $this->response(200, '<html>Portal equivocado</html>'),
            $this->response(200, ['countries' => []]),
        ] as $respuesta) {
            $http = new VogelPortalDiagnosticoFakeHttpClient();
            $http->queueGet($respuesta);

            $resultado = $this->gateway($http)->parametrosExportacion(7);

            self::assertSame(ResultadoParametrosPortal::URL_INVALIDA, $resultado->estado);
        }
    }

    /** @return iterable<string, array{0:int,1:array<string,mixed>|string,2:string,3:string}> */
    public static function respuestasConocidasDeParametros(): iterable
    {
        yield '400 produccion no habilitada' => [
            400,
            ['detail' => 'Producción ARCA no está habilitada'],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'Producción ARCA no está habilitada',
        ];
        yield '400 sin certificado activo' => [
            400,
            ['detail' => 'No existe certificado fiscal activo para el ambiente'],
            ResultadoParametrosPortal::SIN_CERTIFICADO,
            'No existe certificado fiscal activo',
        ];
        yield '403 tipo de comprobante solicitado' => [
            403,
            ['detail' => 'El perfil no permite el tipo de comprobante solicitado'],
            ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA,
            'tipo de comprobante solicitado',
        ];
        yield '403 entidad' => [
            403,
            ['detail' => 'La entidad no está habilitada'],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'entidad',
        ];
        yield '403 servicio' => [
            403,
            ['detail' => 'El servicio no está habilitado'],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'servicio',
        ];
        yield '403 ambiente' => [
            403,
            ['detail' => 'El ambiente no está habilitado'],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'ambiente',
        ];
        yield '403 perfil' => [
            403,
            ['detail' => 'El perfil no tiene acceso'],
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'perfil',
        ];
    }

    /**
     * @dataProvider respuestasConocidasDeParametros
     * @param array<string,mixed>|string $body
     */
    public function testParametros400Y403Conocidos(int $status, array|string $body, string $estado, string $fragmento): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response($status, $body));

        $resultado = $this->gateway($http)->parametrosExportacion(7);

        self::assertSame($estado, $resultado->estado);
        self::assertStringContainsString($fragmento, $resultado->detalle);
    }

    /** @return iterable<string, array{0:int}> */
    public static function rechazosDesconocidos(): iterable
    {
        yield '400 desconocido' => [400];
        yield '403 desconocido' => [403];
    }

    /** @dataProvider rechazosDesconocidos */
    public function testParametros400Y403DesconocidosSanenElTextoDelPortal(int $status): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response($status, [
            'error_message' => 'Motivo raro con la clave ' . self::API_KEY,
        ]));

        $resultado = $this->gateway($http)->parametrosExportacion(7);

        self::assertSame(ResultadoParametrosPortal::RECHAZO_DESCONOCIDO, $resultado->estado);
        self::assertStringContainsString('Motivo raro', $resultado->detalle);
        self::assertStringContainsString('***', $resultado->detalle);
        self::assertStringNotContainsString(self::API_KEY, $resultado->detalle);
    }

    /** @return iterable<string, array{0:int}> */
    public static function estadosInciertos(): iterable
    {
        yield '422' => [422];
        yield '503' => [503];
    }

    /** @dataProvider estadosInciertos */
    public function testParametros422Y503SonCertificadoInciertoConDetalleSaneado(int $status): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet($this->response($status, [
            'detail' => 'ARCA no respondió para la clave ' . self::API_KEY,
        ]));

        $resultado = $this->gateway($http)->parametrosExportacion(7);

        self::assertSame(ResultadoParametrosPortal::CERTIFICADO_INCIERTO, $resultado->estado);
        self::assertStringContainsString('ARCA no respondió', $resultado->detalle);
        self::assertStringContainsString('***', $resultado->detalle);
        self::assertStringNotContainsString(self::API_KEY, $resultado->detalle);
    }

    public function testParametrosSinRespuestaY500SeDiferencianYSanean(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $http->queueGet(new RuntimeException('timeout con ' . self::API_KEY));
        $sinRespuesta = $this->gateway($http)->parametrosExportacion(7);
        self::assertSame(ResultadoParametrosPortal::SIN_RESPUESTA, $sinRespuesta->estado);
        self::assertStringNotContainsString(self::API_KEY, $sinRespuesta->detalle);

        $http2 = new VogelPortalDiagnosticoFakeHttpClient();
        $http2->queueGet($this->response(500, ['message' => 'Error con ' . self::API_KEY]));
        $error = $this->gateway($http2)->parametrosExportacion(7);
        self::assertSame(ResultadoParametrosPortal::ERROR_PORTAL, $error->estado);
        self::assertStringContainsString('HTTP 500', $error->detalle);
        self::assertStringNotContainsString(self::API_KEY, $error->detalle);
    }

    public function testSinConexionNoLlamaHttp(): void
    {
        $http = new VogelPortalDiagnosticoFakeHttpClient();
        $gateway = new VogelPortalArcaGateway(new VogelPortalDiagnosticoFakeStore([]), $http);

        foreach ([
            fn () => $gateway->verificarReferencia(7, 'prueba-conexion-abc'),
            fn () => $gateway->parametrosExportacion(7),
        ] as $operacion) {
            try {
                $operacion();
                self::fail('Sin conexión debía lanzar ArcaConfigurationException.');
            } catch (ArcaConfigurationException) {
                // Esperado.
            }
        }

        self::assertSame([], $http->calls);
    }

    private function gateway(
        VogelPortalDiagnosticoFakeHttpClient $http,
        int $companyId = 7,
        string $baseUrl = 'https://portal.example.test',
        string $ambiente = 'homologacion',
        int $timeout = 30,
    ): VogelPortalArcaGateway {
        $connection = new FacturacionConnection($baseUrl, $ambiente, self::API_KEY, $timeout);

        return new VogelPortalArcaGateway(new VogelPortalDiagnosticoFakeStore([$companyId => $connection]), $http);
    }

    /** @param array<string,mixed>|string $body */
    private function response(int $statusCode, array|string $body): ResponseInterface
    {
        $response = new Response(config('App'));
        $response->setStatusCode($statusCode);
        $response->setBody(is_string($body) ? $body : (string) json_encode($body));

        return $response;
    }
}
