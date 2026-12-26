<?php

declare(strict_types=1);

use App\Application\Facturacion\CargarAlicuotasIvaEstandar;
use App\Application\Facturacion\GetConfiguracionFacturacion;
use App\Application\Facturacion\GuardarConexionFacturacion;
use App\Application\Facturacion\GuardarEmisorFiscal;
use App\Application\Facturacion\Port\DiagnosticoPortalFacturacion;
use App\Application\Facturacion\ProbarConexionFacturacion;
use App\Application\Facturacion\ResultadoParametrosPortal;
use App\Application\Facturacion\ResultadoVerificacionPortal;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteReadModel;
use App\Infrastructure\Facturacion\CodeIgniterEmisorFiscalReader;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionSettings;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionStore;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;

/**
 * HTTP de Facturación → Configuración (H4): conexión con el Portal Vogel,
 * emisor fiscal y alícuotas estándar.
 *
 * Usa la sesión real (AuthFilter carga el actor desde las tablas de
 * identidad), los casos de uso reales sobre SQLite y un encrypter reversible:
 * lo que se prueba es la pantalla —permiso `facturacion.configurar`, CSRF,
 * cifrado con el mismo formato que lee el gateway, aislamiento por empresa y
 * que la clave nunca aparece en la respuesta, el input recordado ni la
 * auditoría.
 */
final class FacturacionConfiguracionHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const CLAVE = 'clave-http-no-es-real';

    private \CodeIgniter\Database\BaseConnection $database;
    private FacturacionConfiguracionPayloadRenderer $renderer;
    private FacturacionConfiguracionEncrypterHttpFake $encrypter;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');

        $this->buildIdentitySchema();
        $this->buildFacturacionSchema();

        $this->encrypter = new FacturacionConfiguracionEncrypterHttpFake();
        \CodeIgniter\Config\Services::injectMock('encrypter', $this->encrypter);
        Services::injectMock('renderer', $this->renderer = new FacturacionConfiguracionPayloadRenderer());
    }

    protected function tearDown(): void
    {
        \CodeIgniter\Config\Services::injectMock('encrypter', null);

        if (isset($this->database)) {
            $this->dropTables();
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }

        parent::tearDown();
    }

    public function testServicesAreWired(): void
    {
        self::assertInstanceOf(GetConfiguracionFacturacion::class, service('getConfiguracionFacturacion'));
        self::assertInstanceOf(GuardarConexionFacturacion::class, service('guardarConexionFacturacion'));
        self::assertInstanceOf(GuardarEmisorFiscal::class, service('guardarEmisorFiscal'));
        self::assertInstanceOf(CargarAlicuotasIvaEstandar::class, service('cargarAlicuotasIvaEstandar'));
        self::assertInstanceOf(ProbarConexionFacturacion::class, service('probarConexionFacturacion'));
    }

    public function testAnonymousIsSentToLogin(): void
    {
        $this->get('mantenimiento/facturacion/configuracion')->assertRedirect();
        // Con CSRF valido (como lo envia el navegador): el filtro de auth
        // manda al login antes de tocar el controlador.
        $this->post('mantenimiento/facturacion/configuracion/conexion', $this->form($this->conexionPayload()))->assertRedirect();
        $this->post('mantenimiento/facturacion/configuracion/emisor', $this->form($this->emisorPayload()))->assertRedirect();
        $this->post('mantenimiento/facturacion/configuracion/alicuotas', $this->form([]))->assertRedirect();
        $this->get('mantenimiento/facturacion/configuracion/probar')->assertRedirect();
    }

    public function testEveryConfigRouteRequiresTheConfigurePermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        $expected = [
            "get('facturacion/configuracion'" => 'facturacion.configurar',
            "get('facturacion/configuracion/probar'" => 'facturacion.configurar',
            "post('facturacion/configuracion/conexion'" => 'facturacion.configurar',
            "post('facturacion/configuracion/emisor'" => 'facturacion.configurar',
            "post('facturacion/configuracion/alicuotas'" => 'facturacion.configurar',
        ];

        foreach ($expected as $route => $permission) {
            self::assertMatchesRegularExpression(
                '#\$routes->' . preg_quote($route, '#') . ",[^\\n]*'auth', 'permission:" . preg_quote($permission, '#') . "'#",
                $routes,
                $route,
            );
        }
    }

    public function testViewerOrEmitterWithoutConfigureCannotUseTheConfigScreen(): void
    {
        // Usuario 12: ver + emitir + imprimir, pero sin configurar.
        $this->actingAs(12)->get('mantenimiento/facturacion/configuracion')->assertStatus(403);
        $this->actingAs(12)->post('mantenimiento/facturacion/configuracion/conexion', $this->form($this->conexionPayload()))->assertStatus(403);
        $this->actingAs(12)->post('mantenimiento/facturacion/configuracion/emisor', $this->form($this->emisorPayload()))->assertStatus(403);
        $this->actingAs(12)->post('mantenimiento/facturacion/configuracion/alicuotas', $this->form([]))->assertStatus(403);
        $this->actingAs(12)->get('mantenimiento/facturacion/configuracion/probar')->assertStatus(403);

        self::assertSame(0, $this->database->table('facturacion_conexiones')->countAllResults());
    }

    public function testSuperAdminWithoutCompanyCannotConfigure(): void
    {
        $this->actingAs(15)->get('mantenimiento/facturacion/configuracion')->assertStatus(403);
        $this->actingAs(15)->get('mantenimiento/facturacion/configuracion/probar')->assertStatus(403);
    }

    public function testConfigurerOnlySeesTheConfigPageWithItsCompanyData(): void
    {
        // Usuario 17: solo facturacion.configurar, empresa 7.
        $this->actingAs(17)->get('mantenimiento/facturacion/configuracion')->assertStatus(200);

        $appPayload = $this->payload();
        self::assertSame('facturacion-configuracion', $appPayload['page']);

        $data = $appPayload['data'];
        self::assertNull($data['conexion']);
        self::assertSame('23280597864', $data['emisor']['cuit']);
        self::assertSame(1, count($data['alicuotas']));
        self::assertSame(['homologacion', 'produccion'], $data['ambientes']);
        self::assertSame('Responsable Inscripto', $data['condicionesIva'][1]);
        self::assertSame('CUIT', $data['tiposDocumento'][80]);
        self::assertSame([
            'conexion' => base_url('mantenimiento/facturacion/configuracion/conexion'),
            'probar' => base_url('mantenimiento/facturacion/configuracion/probar'),
            'emisor' => base_url('mantenimiento/facturacion/configuracion/emisor'),
            'alicuotas' => base_url('mantenimiento/facturacion/configuracion/alicuotas'),
            'list' => base_url('mantenimiento/facturacion'),
            'portal' => base_url('inicio'),
        ], $data['urls']);
        self::assertTrue($data['permissions']['configurar']);
        self::assertFalse($data['permissions']['ver']);
        self::assertSame([], $data['old']['conexion'], 'Sin input recordado no se envían claves vacías que pisen los valores guardados.');
        self::assertSame([], $data['old']['emisor'], 'Sin input recordado no se envían claves vacías que pisen los valores guardados.');

        // El portal lleva al usuario solo-configurador directo a esta pantalla.
        $billing = array_values(array_filter(
            $appPayload['moduleNavigation'] ?? [],
            static fn (array $item): bool => ($item['key'] ?? '') === 'module-billing',
        ))[0] ?? null;
        self::assertNotNull($billing);
        self::assertSame(base_url('mantenimiento/facturacion/configuracion'), $billing['href']);

        $labels = array_column($appPayload['navigation'] ?? [], 'label');
        self::assertContains('Configuración', $labels);
    }

    public function testSaveConnectionEncryptsAuditsAndTheGatewayCanReadIt(): void
    {
        $response = $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        );

        $response->assertRedirect();
        self::assertStringContainsString(
            'configuracion#conexion',
            str_replace('\\', '/', (string) $response->response()->getHeaderLine('Location')),
        );
        self::assertStringContainsString('conexión con el Portal Vogel quedó guardada', (string) session()->getFlashdata('success'));

        $row = $this->database->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertStringNotContainsString(self::CLAVE, (string) $row['api_key_cifrada'], 'La clave nunca se guarda en texto plano.');
        self::assertSame(
            self::CLAVE,
            $this->encrypter->decrypt((string) base64_decode((string) $row['api_key_cifrada'], true)),
            'Mismo formato que descifra el store del gateway.',
        );
        self::assertSame('20233472035', $row['cuit_emisor'], 'El CUIT con guiones se normaliza a dígitos.');
        self::assertSame(1, (int) $row['activo']);

        $connection = (new CodeIgniterFacturacionConnectionStore($this->database))->forCompany(7);
        self::assertNotNull($connection);
        self::assertSame(self::CLAVE, $connection->apiKey);

        $audit = $this->database->table('auditoria')->where('accion', 'facturacion.conexion_guardada')->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertSame(7, (int) $audit['empresa_id']);
        self::assertStringNotContainsString(self::CLAVE, (string) $audit['valores_nuevos']);
        self::assertStringNotContainsString((string) $row['api_key_cifrada'], (string) $audit['valores_nuevos']);
        $nuevos = json_decode((string) $audit['valores_nuevos'], true);
        self::assertTrue($nuevos['clave_configurada']);
        self::assertTrue($nuevos['clave_actualizada']);

        // La pagina vuelve a abrirse sin la clave ni el valor cifrado en ninguna parte.
        $this->actingAs(17)->get('mantenimiento/facturacion/configuracion')->assertStatus(200);
        $payloadJson = (string) json_encode($this->payload());
        self::assertStringNotContainsString(self::CLAVE, $payloadJson);
        self::assertStringNotContainsString((string) $row['api_key_cifrada'], $payloadJson);
        self::assertTrue($this->payload()['data']['conexion']['tiene_api_key']);
    }

    public function testSaveConnectionWithEmptyKeyConservesTheStoredKey(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        )->assertRedirect();

        $cifrada = (string) $this->database->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray()['api_key_cifrada'];

        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload(['api_key' => '', 'base_url' => 'https://portal.nuevo.example.test'])),
        )->assertRedirect();

        $row = $this->database->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray();
        self::assertSame($cifrada, (string) $row['api_key_cifrada'], 'Con la clave vacia se conserva la cifrada.');
        self::assertSame('https://portal.nuevo.example.test', $row['base_url']);
        self::assertSame(1, $this->database->table('facturacion_conexiones')->countAllResults());
    }

    public function testInvalidConnectionShowsHumanErrorAndDoesNotRememberTheTypedKey(): void
    {
        $response = $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload(['base_url' => 'http://portal.example.test'])),
        );

        $response->assertRedirect();
        self::assertStringContainsString('https://', (string) session()->getFlashdata('error'));
        self::assertSame(0, $this->database->table('facturacion_conexiones')->countAllResults());

        $old = session()->getFlashdata('_ci_old_input');
        self::assertIsArray($old);
        self::assertArrayNotHasKey('api_key', $old['post'] ?? [], 'La clave tipeada no queda en el input recordado.');
        self::assertStringNotContainsString(self::CLAVE, (string) json_encode($old));
    }

    public function testConnectionPostWithoutCsrfIsRejected(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->actingAs(17)->post('mantenimiento/facturacion/configuracion/conexion', $this->conexionPayload());
    }

    public function testSaveIssuerPersistsNormalizedForActorCompany(): void
    {
        $response = $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/emisor',
            $this->form($this->emisorPayload(['razon_social' => 'Empresa Siete Nueva S.A.', 'cuit' => '20-23347203-5'])),
        );

        $response->assertRedirect();
        self::assertStringContainsString('emisor fiscal quedaron guardados', (string) session()->getFlashdata('success'));

        $row = $this->database->table('facturacion_emisores')->where('empresa_id', 7)->get()->getRowArray();
        self::assertSame('20233472035', $row['cuit']);
        self::assertSame('Empresa Siete Nueva S.A.', $row['razon_social']);
        self::assertSame(1, $this->database->table('facturacion_emisores')->where('empresa_id', 7)->countAllResults());

        $audit = $this->database->table('auditoria')->where('accion', 'facturacion.emisor_guardado')->get()->getRowArray();
        self::assertNotNull($audit);
        self::assertStringContainsString('Empresa Siete Nueva S.A.', (string) $audit['valores_nuevos']);
        self::assertStringContainsString('PAWLUK DUBLIN', (string) $audit['valores_anteriores']);
    }

    public function testInvalidIssuerDoesNotPersistAndShowsHumanError(): void
    {
        $antes = $this->database->table('facturacion_emisores')->where('empresa_id', 7)->get()->getRowArray();

        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/emisor',
            $this->form($this->emisorPayload(['domicilio' => ''])),
        )->assertRedirect();

        self::assertStringContainsString('domicilio', (string) session()->getFlashdata('error'));
        $despues = $this->database->table('facturacion_emisores')->where('empresa_id', 7)->get()->getRowArray();
        self::assertSame($antes['razon_social'], $despues['razon_social']);
    }

    public function testSeedRatesTwiceDoesNotDuplicate(): void
    {
        // Empresa 7 ya tiene una alicuota (codigo 5): la carga inserta las otras 5.
        $this->actingAs(17)->post('mantenimiento/facturacion/configuracion/alicuotas', $this->form([]))->assertRedirect();
        self::assertStringContainsString('Se cargaron 5', (string) session()->getFlashdata('success'));
        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());

        $this->actingAs(17)->post('mantenimiento/facturacion/configuracion/alicuotas', $this->form([]))->assertRedirect();
        self::assertStringContainsString('ya estaban cargadas', (string) session()->getFlashdata('success'));
        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());

        $audits = $this->database->table('auditoria')->where('accion', 'facturacion.alicuotas_cargadas')->countAllResults();
        self::assertSame(1, $audits, 'Solo audita la carga que efectivamente inserto.');
    }

    public function testAnotherCompanyAdminNeitherSeesNorOverwrites(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        )->assertRedirect();

        $this->actingAs(18)->get('mantenimiento/facturacion/configuracion')->assertStatus(200);
        $dataOcho = $this->payload()['data'];
        self::assertNull($dataOcho['conexion'], 'No ve la conexion de la empresa 7.');
        self::assertNull($dataOcho['emisor']);
        self::assertSame([], $dataOcho['alicuotas']);

        $this->actingAs(18)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload(['api_key' => 'clave-ocho-no-real', 'base_url' => 'https://portal.ocho.example.test'])),
        )->assertRedirect();
        $this->actingAs(18)->post('mantenimiento/facturacion/configuracion/alicuotas', $this->form([]))->assertRedirect();

        $siete = (new CodeIgniterFacturacionConnectionStore($this->database))->forCompany(7);
        $ocho = (new CodeIgniterFacturacionConnectionStore($this->database))->forCompany(8);
        self::assertNotNull($siete);
        self::assertNotNull($ocho);
        self::assertSame(self::CLAVE, $siete->apiKey, 'La empresa 7 conserva su clave.');
        self::assertSame('clave-ocho-no-real', $ocho->apiKey);
        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 8)->countAllResults());
        self::assertSame(1, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults(), 'Las alicuotas de la 8 no se mezclan con las de la 7.');
    }

    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    public function testProbarConexionSinConexionDevuelve200ConErrorYNoLlamaAlPortal(): void
    {
        $diagnostico = new FacturacionConfiguracionHttpFakeDiagnostico();
        $this->injectarPrueba($diagnostico);

        $resultado = $this->actingAs(17)->get('mantenimiento/facturacion/configuracion/probar');
        $response = $resultado->response();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', strtolower($response->getHeaderLine('Cache-Control')));
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('error', $body['estado']);
        self::assertSame('Hay algo que corregir', $body['titulo']);
        self::assertSame('conexion', $body['controles'][0]['clave']);
        self::assertSame('error', $body['controles'][0]['estado']);
        self::assertSame('emisor', $body['controles'][5]['clave']);
        self::assertSame('ok', $body['controles'][5]['estado']);
        self::assertSame('alicuotas', $body['controles'][6]['clave']);
        self::assertSame('ok', $body['controles'][6]['estado']);
        self::assertNull($body['nota']);
        self::assertSame([], $diagnostico->companies, 'Sin conexión guardada no se consulta el Portal.');
    }

    public function testProbarConexionConfiguradaDevuelveChecklistSinCacheYSinCambiarTablas(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        )->assertRedirect();

        $cifrada = (string) $this->database->table('facturacion_conexiones')
            ->where('empresa_id', 7)->get()->getRowArray()['api_key_cifrada'];
        $diagnostico = new FacturacionConfiguracionHttpFakeDiagnostico();
        $this->injectarPrueba($diagnostico);
        $antes = $this->conteosFacturacion();

        $resultado = $this->actingAs(17)->get('mantenimiento/facturacion/configuracion/probar');
        $response = $resultado->response();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', strtolower($response->getHeaderLine('Cache-Control')));
        self::assertStringContainsString('application/json', strtolower($response->getHeaderLine('Content-Type')));

        $crudo = (string) $response->getBody();
        self::assertStringNotContainsString(self::CLAVE, $crudo);
        self::assertStringNotContainsString($cifrada, $crudo);
        $body = json_decode($crudo, true);
        self::assertSame('ok', $body['estado']);
        self::assertSame('Todo listo para facturar', $body['titulo']);
        self::assertSame('produccion', $body['ambiente']);
        self::assertSame('Producción (facturas reales)', $body['ambiente_label']);
        self::assertSame(
            'No se emitió ninguna factura. La habilitación de cada punto de venta y tipo de comprobante la confirma ARCA al emitir.',
            $body['nota'],
        );
        self::assertSame(
            ['conexion', 'portal', 'clave', 'empresa', 'certificado', 'emisor', 'alicuotas'],
            array_column($body['controles'], 'clave'),
        );
        foreach ($body['controles'] as $control) {
            self::assertSame('ok', $control['estado'], $control['clave']);
        }

        self::assertSame([7, 7], $diagnostico->companies, 'Usa solo la empresa del actor.');
        self::assertCount(1, $diagnostico->referencias);
        self::assertStringStartsWith('prueba-conexion-', $diagnostico->referencias[0]);
        self::assertSame(1, $diagnostico->parametrosCalls);
        self::assertSame($antes, $this->conteosFacturacion(), 'La prueba no cambia ninguna tabla.');
    }

    public function testProbarConexionConErroresEsHttp200YNoFiltraLaClave(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        )->assertRedirect();

        $diagnostico = new FacturacionConfiguracionHttpFakeDiagnostico();
        $diagnostico->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::CLAVE_RECHAZADA,
            'La clave ' . self::CLAVE . ' fue rechazada',
        );
        $this->injectarPrueba($diagnostico);
        $antes = $this->conteosFacturacion();

        $resultado = $this->actingAs(17)->get('mantenimiento/facturacion/configuracion/probar');
        $response = $resultado->response();

        self::assertSame(200, $response->getStatusCode(), 'Un resultado con errores es HTTP 200: la prueba se hizo.');
        self::assertStringContainsString('no-store', strtolower($response->getHeaderLine('Cache-Control')));
        $crudo = (string) $response->getBody();
        self::assertStringNotContainsString(self::CLAVE, $crudo);
        self::assertStringContainsString('***', $crudo);
        $body = json_decode($crudo, true);
        self::assertSame('error', $body['estado']);
        self::assertSame('Hay algo que corregir', $body['titulo']);
        self::assertNull($body['nota']);
        self::assertSame('ok', $body['controles'][1]['estado']);
        self::assertSame('error', $body['controles'][2]['estado']);
        self::assertSame('sin_comprobar', $body['controles'][3]['estado']);
        self::assertSame('sin_comprobar', $body['controles'][4]['estado']);
        self::assertSame(0, $diagnostico->parametrosCalls);
        self::assertSame($antes, $this->conteosFacturacion());
    }

    public function testProbarConexionUsaSoloLaConexionYLosDatosDeLaEmpresaDelActor(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload(['ambiente' => 'produccion'])),
        )->assertRedirect();
        $this->actingAs(18)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload([
                'base_url' => 'https://portal8.example.test',
                'ambiente' => 'homologacion',
            ])),
        )->assertRedirect();

        $diagnostico = new FacturacionConfiguracionHttpFakeDiagnostico();
        $this->injectarPrueba($diagnostico);

        $resultado = $this->actingAs(18)->get('mantenimiento/facturacion/configuracion/probar');
        $response = $resultado->response();
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);

        self::assertSame('homologacion', $body['ambiente']);
        self::assertSame('Homologación (pruebas)', $body['ambiente_label']);
        self::assertSame('error', $body['controles'][5]['estado'], 'El emisor de la empresa 8 no está cargado: no usa el de la 7.');
        self::assertSame('error', $body['controles'][6]['estado'], 'Las alícuotas de la empresa 8 no están cargadas: no usa las de la 7.');
        self::assertSame([8, 8], $diagnostico->companies);
        self::assertNotContains(7, $diagnostico->companies);
    }

    public function testProbarConexionFallaInesperadaDevuelve500GenericoSinLaClave(): void
    {
        $this->actingAs(17)->post(
            'mantenimiento/facturacion/configuracion/conexion',
            $this->form($this->conexionPayload()),
        )->assertRedirect();

        $diagnostico = new FacturacionConfiguracionHttpFakeDiagnostico();
        $diagnostico->falla = new RuntimeException('Falla inesperada con ' . self::CLAVE);
        $this->injectarPrueba($diagnostico);
        $antes = $this->conteosFacturacion();

        $resultado = $this->actingAs(17)->get('mantenimiento/facturacion/configuracion/probar');
        $response = $resultado->response();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('no-store', strtolower($response->getHeaderLine('Cache-Control')));
        $crudo = (string) $response->getBody();
        self::assertStringNotContainsString(self::CLAVE, $crudo);
        self::assertStringNotContainsString('Falla inesperada', $crudo);
        $body = json_decode($crudo, true);
        self::assertArrayHasKey('error', $body);
        self::assertStringContainsString('No se pudo completar la prueba de conexión', $body['error']);
        self::assertSame($antes, $this->conteosFacturacion());
    }

    private function injectarPrueba(FacturacionConfiguracionHttpFakeDiagnostico $diagnostico): void
    {
        Services::injectMock('probarConexionFacturacion', new ProbarConexionFacturacion(
            new CodeIgniterFacturacionConnectionStore($this->database),
            new CodeIgniterFacturacionConnectionSettings($this->database),
            $diagnostico,
            new CodeIgniterEmisorFiscalReader($this->database),
            new CodeIgniterComprobanteReadModel($this->database),
        ));
    }

    /** @return array<string,int> */
    private function conteosFacturacion(): array
    {
        $conteos = [];
        foreach (['facturacion_conexiones', 'facturacion_emisores', 'facturacion_referencias_contables', 'auditoria'] as $tabla) {
            $conteos[$tabla] = $this->database->table($tabla)->countAllResults();
        }

        return $conteos;
    }

    /** @param array<string,mixed> $fields @return array<string,mixed> */
    private function form(array $fields): array
    {
        return $fields + [csrf_token() => csrf_hash()];
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function conexionPayload(array $overrides = []): array
    {
        return array_replace([
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'produccion',
            'api_key' => self::CLAVE,
            'timeout_segundos' => '30',
            'cuit_emisor' => '20-23347203-5',
        ], $overrides);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function emisorPayload(array $overrides = []): array
    {
        return array_replace([
            'cuit' => '20233472035',
            'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'nombre_fantasia' => 'TSA',
            'domicilio' => 'Concepción del Uruguay 2064',
            'localidad' => 'Oberá',
            'provincia' => 'Misiones',
            'codigo_postal' => '3360',
            'condicion_iva_id' => '1',
            'ingresos_brutos' => '9146718849',
            'inicio_actividades' => '2009-07-01',
        ], $overrides);
    }

    /** @return array<string,mixed> */
    private function payload(): array
    {
        return $this->renderer->data['appPayload'] ?? [];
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
            ['id' => 15, 'empresa_id' => null, 'nombre' => 'Superadmin', 'email' => 'super@example.test', 'activo' => 1, 'es_superadmin' => 1, 'deleted_at' => null],
            ['id' => 17, 'empresa_id' => 7, 'nombre' => 'Configurador', 'email' => 'configura@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 18, 'empresa_id' => 8, 'nombre' => 'Configurador ocho', 'email' => 'configura8@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador de facturación'],
            ['id' => 5, 'nombre' => 'Configuración de facturación'],
            ['id' => 6, 'nombre' => 'Configuración de facturación (otra empresa)'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'facturacion.ver'],
            ['id' => 2, 'clave' => 'facturacion.emitir'],
            ['id' => 3, 'clave' => 'facturacion.imprimir'],
            ['id' => 4, 'clave' => 'viajes.ver'],
            ['id' => 5, 'clave' => 'facturacion.configurar'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 17, 'rol_id' => 5],
            ['usuario_id' => 18, 'rol_id' => 6],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 1, 'permiso_id' => 2],
            ['rol_id' => 1, 'permiso_id' => 3],
            ['rol_id' => 1, 'permiso_id' => 4],
            ['rol_id' => 5, 'permiso_id' => 5],
            ['rol_id' => 6, 'permiso_id' => 5],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 1],
            ['usuario_id' => 17, 'sucursal_id' => 1],
            ['usuario_id' => 18, 'sucursal_id' => 9],
        ]);
    }

    private function buildFacturacionSchema(): void
    {
        // Espejo de las migraciones de Facturación (tipos reales de columna).
        $this->database->query(
            'CREATE TABLE facturacion_conexiones (
                id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL UNIQUE,
                base_url VARCHAR(255) NOT NULL, ambiente VARCHAR(20) NOT NULL,
                api_key_cifrada TEXT NOT NULL, timeout_segundos INT NOT NULL DEFAULT 60,
                cuit_emisor VARCHAR(11) NULL, activo TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_emisores (
                id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL UNIQUE,
                cuit VARCHAR(11) NOT NULL, razon_social VARCHAR(180) NOT NULL,
                nombre_fantasia VARCHAR(180) NULL, domicilio VARCHAR(240) NOT NULL,
                localidad VARCHAR(120) NOT NULL, provincia VARCHAR(120) NOT NULL,
                codigo_postal VARCHAR(20) NOT NULL, condicion_iva_id INT NOT NULL,
                ingresos_brutos VARCHAR(40) NULL, inicio_actividades DATE NULL,
                activo TINYINT NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_referencias_contables (
                id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL,
                codigo_arca INT NOT NULL, nombre VARCHAR(100) NOT NULL,
                porcentaje DECIMAL(6,3) NOT NULL, activo TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query('CREATE UNIQUE INDEX uq_facturacion_referencias_empresa_codigo ON facturacion_referencias_contables (empresa_id, codigo_arca)');
        // Espejo de la tabla de auditoría transversal (CodeIgniterAuditTrail).
        $this->database->query(
            'CREATE TABLE auditoria (
                id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INT NULL, sucursal_id INT NULL,
                actor_usuario_id INT NULL, actor_empresa_id INT NULL, alcance VARCHAR(20) NOT NULL,
                accion VARCHAR(100) NOT NULL, entidad VARCHAR(100) NOT NULL, entidad_id VARCHAR(100) NULL,
                valores_anteriores TEXT NULL, valores_nuevos TEXT NULL, motivo VARCHAR(255) NULL,
                ip VARCHAR(45) NULL, user_agent VARCHAR(255) NULL, request_id VARCHAR(36) NULL,
                fecha DATETIME NOT NULL, created_at DATETIME NULL)'
        );

        $this->database->table('facturacion_emisores')->insert([
            'empresa_id' => 7, 'cuit' => '23280597864', 'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'nombre_fantasia' => 'TSA', 'domicilio' => 'Concepción del Uruguay 2064', 'localidad' => 'Oberá',
            'provincia' => 'Misiones', 'codigo_postal' => '3360', 'condicion_iva_id' => 1,
            'ingresos_brutos' => '9146718849', 'inicio_actividades' => '2009-07-01', 'activo' => 1,
        ]);
        $this->database->table('facturacion_referencias_contables')->insert([
            'empresa_id' => 7, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1,
        ]);
    }

    private function dropTables(): void
    {
        $tables = [
            'auditoria', 'facturacion_referencias_contables', 'facturacion_emisores', 'facturacion_conexiones',
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas',
        ];

        $forge = Database::forge($this->database);
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }
    }
}

/** Captura el payload que el controlador entrega a la vista, sin renderizar el bundle. */
final class FacturacionConfiguracionPayloadRenderer implements RendererInterface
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

/** Encrypter reversible de test: mismo contrato que en FacturacionConnectionStoreTest. */
final class FacturacionConfiguracionEncrypterHttpFake
{
    public function encrypt(string $value): string
    {
        return 'cipher-http:' . base64_encode($value);
    }

    public function decrypt(string $value): string
    {
        if (! str_starts_with($value, 'cipher-http:')) {
            return '';
        }

        $decoded = base64_decode(substr($value, strlen('cipher-http:')), true);

        return $decoded === false ? '' : $decoded;
    }
}
/** Diagnóstico remoto falso para el HTTP de Configuración de facturación. */
final class FacturacionConfiguracionHttpFakeDiagnostico implements DiagnosticoPortalFacturacion
{
    public ResultadoVerificacionPortal $verificacion;

    public ResultadoParametrosPortal $parametros;

    /** @var list<int> */
    public array $companies = [];

    /** @var list<string> */
    public array $referencias = [];

    public int $parametrosCalls = 0;

    public ?Throwable $falla = null;

    public function __construct()
    {
        $this->verificacion = new ResultadoVerificacionPortal(ResultadoVerificacionPortal::CLAVE_VALIDA);
        $this->parametros = new ResultadoParametrosPortal(ResultadoParametrosPortal::OK, '', '20233472035');
    }

    public function verificarReferencia(int $companyId, string $referencia): ResultadoVerificacionPortal
    {
        $this->companies[] = $companyId;
        $this->referencias[] = $referencia;

        if ($this->falla !== null) {
            throw $this->falla;
        }

        return $this->verificacion;
    }

    public function parametrosExportacion(int $companyId): ResultadoParametrosPortal
    {
        $this->companies[] = $companyId;
        $this->parametrosCalls++;

        return $this->parametros;
    }
}

