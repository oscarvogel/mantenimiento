<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\ConexionFacturacionInput;
use App\Application\Facturacion\ConexionFacturacionVista;
use App\Application\Facturacion\ControlPruebaConexion;
use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\Port\DiagnosticoPortalFacturacion;
use App\Application\Facturacion\Port\EmisorFiscalReader;
use App\Application\Facturacion\Port\FacturacionConnectionSettings;
use App\Application\Facturacion\Port\FacturacionConnectionStore;
use App\Application\Facturacion\ProbarConexionFacturacion;
use App\Application\Facturacion\ResultadoParametrosPortal;
use App\Application\Facturacion\ResultadoPruebaConexion;
use App\Application\Facturacion\ResultadoVerificacionPortal;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;

/**
 * «Probar conexión» de Configuración de facturación: permiso, empresa del
 * actor, interpretación de las respuestas del Portal y regla de resultado.
 *
 * Se prueba con dobles solo en los puertos, sin red y sin base de datos: el
 * caso de uso no emite ni escribe nada.
 */
final class ProbarConexionFacturacionTest extends TestCase
{
    private const CLAVE = 'sk-prueba-conexion-no-es-real';

    private function actor(array $permisos = ['facturacion.configurar'], int $companyId = 7): ActorContext
    {
        return new ActorContext(12, $companyId, false, true, [], $permisos, []);
    }

    /** @return array{store:PruebaConexionFakeConnectionStore,settings:PruebaConexionFakeSettings,diagnostico:PruebaConexionFakeDiagnostico,emisores:PruebaConexionFakeEmisores,readModel:PruebaConexionFakeReadModel} */
    private function escenario(string $ambiente = 'homologacion', ?string $cuitEmisor = '20233472035'): array
    {
        $store = new PruebaConexionFakeConnectionStore();
        $store->conexion = new FacturacionConnection(
            'https://portal.example.test',
            $ambiente,
            self::CLAVE,
            45,
            $cuitEmisor,
        );

        $settings = new PruebaConexionFakeSettings();
        $settings->vista = new ConexionFacturacionVista(
            3,
            'https://portal.example.test',
            $ambiente,
            45,
            $cuitEmisor,
            true,
            true,
            '2026-12-20 09:30:00',
        );

        $diagnostico = new PruebaConexionFakeDiagnostico();
        $diagnostico->verificacion = new ResultadoVerificacionPortal(ResultadoVerificacionPortal::CLAVE_VALIDA);
        $diagnostico->parametros = new ResultadoParametrosPortal(ResultadoParametrosPortal::OK, '', '20233472035');

        $emisores = new PruebaConexionFakeEmisores();
        $emisores->emisor = new EmisorFiscal(
            cuit: '20233472035',
            razonSocial: 'Empresa Ejemplo S.A.',
            nombreFantasia: 'Ejemplo',
            domicilio: 'Concepción del Uruguay 2064',
            localidad: 'Oberá',
            provincia: 'Misiones',
            codigoPostal: '3360',
            condicionIvaId: 1,
        );

        $readModel = new PruebaConexionFakeReadModel();
        $readModel->alicuotas = [
            ['id' => 1, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000'],
        ];

        return [
            'store' => $store,
            'settings' => $settings,
            'diagnostico' => $diagnostico,
            'emisores' => $emisores,
            'readModel' => $readModel,
        ];
    }

    /** @param array<string,mixed> $escenario */
    private function caso(array $escenario): ProbarConexionFacturacion
    {
        return new ProbarConexionFacturacion(
            $escenario['store'],
            $escenario['settings'],
            $escenario['diagnostico'],
            $escenario['emisores'],
            $escenario['readModel'],
        );
    }

    /** @return array{clarve:string,clave:string,titulo:string,estado:string,mensaje:string} */
    private function control(ResultadoPruebaConexion $resultado, string $clave): array
    {
        $datos = $resultado->toArray();
        foreach ($datos['controles'] as $control) {
            if ($control['clave'] === $clave) {
                return $control;
            }
        }

        self::fail('No se encontró el control ' . $clave . '.');
    }

    public function testExigeElPermisoDeConfigurarYEmpresaDelActor(): void
    {
        $escenario = $this->escenario();
        $caso = $this->caso($escenario);

        try {
            $caso->execute($this->actor(['facturacion.ver']));
            self::fail('Debió exigir facturacion.configurar.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('configurar', $exception->getMessage());
        }

        $superadmin = new ActorContext(1, null, true, true, [], ['facturacion.configurar'], []);
        try {
            $caso->execute($superadmin);
            self::fail('El superadministrador global no opera facturación.');
        } catch (DomainException) {
            // Esperado.
        }

        self::assertSame([], $escenario['diagnostico']->companies, 'Sin permiso no se consulta el Portal.');
        self::assertSame([], $escenario['store']->companies);
    }

    public function testSinConexionDevuelveErrorNoLlamaAlPortalPeroEvaluaEmisorYAlicuotas(): void
    {
        $escenario = $this->escenario('produccion');
        $escenario['store']->conexion = null;
        $escenario['settings']->vista = null;

        $resultado = $this->caso($escenario)->execute($this->actor());
        $datos = $resultado->toArray();

        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $datos['estado']);
        self::assertSame(ResultadoPruebaConexion::TITULO_ERROR, $datos['titulo']);
        self::assertNull($datos['nota']);
        self::assertNull($datos['ambiente'], 'Sin conexión guardada no hay ambiente que informar.');
        self::assertSame('Sin ambiente configurado', $datos['ambiente_label']);
        self::assertSame(
            ['conexion', 'portal', 'clave', 'empresa', 'certificado', 'emisor', 'alicuotas'],
            array_column($datos['controles'], 'clave'),
        );
        $conexion = $this->control($resultado, 'conexion');
        self::assertSame(ControlPruebaConexion::ERROR, $conexion['estado']);
        self::assertStringContainsString('No hay una conexión guardada', $conexion['mensaje']);
        foreach (['portal', 'clave', 'empresa', 'certificado'] as $clave) {
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, $clave)['estado']);
        }
        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'emisor')['estado']);
        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'alicuotas')['estado']);
        self::assertSame([], $escenario['diagnostico']->companies);
    }

    public function testConexionInactivaInformaElMotivoYNoConsultaElPortal(): void
    {
        $escenario = $this->escenario();
        $escenario['store']->conexion = null;
        $escenario['settings']->vista = new ConexionFacturacionVista(
            id: 3,
            baseUrl: 'https://portal.example.test',
            ambiente: 'homologacion',
            timeoutSegundos: 45,
            cuitEmisor: '20233472035',
            activo: false,
            tieneApiKey: true,
            actualizadoEn: '2026-12-20 09:30:00',
        );

        $resultado = $this->caso($escenario)->execute($this->actor());

        $conexion = $this->control($resultado, 'conexion');
        self::assertSame(ControlPruebaConexion::ERROR, $conexion['estado']);
        self::assertStringContainsString('está inactiva', $conexion['mensaje']);
        self::assertStringContainsString('Guardala de nuevo', $conexion['mensaje']);
        foreach (['portal', 'clave', 'empresa', 'certificado'] as $clave) {
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, $clave)['estado']);
        }
        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
        self::assertSame([], $escenario['diagnostico']->companies);
    }

    public function testConexionSinClaveCargadaInformaElMotivoYNoConsultaElPortal(): void
    {
        $escenario = $this->escenario();
        $escenario['store']->conexion = null;
        $escenario['settings']->vista = new ConexionFacturacionVista(
            id: 3,
            baseUrl: 'https://portal.example.test',
            ambiente: 'homologacion',
            timeoutSegundos: 45,
            cuitEmisor: '20233472035',
            activo: true,
            tieneApiKey: false,
            actualizadoEn: '2026-12-20 09:30:00',
        );

        $resultado = $this->caso($escenario)->execute($this->actor());

        $conexion = $this->control($resultado, 'conexion');
        self::assertSame(ControlPruebaConexion::ERROR, $conexion['estado']);
        self::assertStringContainsString('no tiene clave de API', $conexion['mensaje']);
        self::assertStringContainsString('Cargá la clave de API', $conexion['mensaje']);
        foreach (['portal', 'clave', 'empresa', 'certificado'] as $clave) {
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, $clave)['estado']);
        }
        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
        self::assertSame([], $escenario['diagnostico']->companies);
    }

    public function testConexionActivaConClaveIlegiblePideVolverACargarla(): void
    {
        $escenario = $this->escenario();
        $escenario['store']->conexion = null;

        $resultado = $this->caso($escenario)->execute($this->actor());

        $conexion = $this->control($resultado, 'conexion');
        self::assertSame(ControlPruebaConexion::ERROR, $conexion['estado']);
        self::assertSame(
            'La clave guardada no se puede leer. Volvé a cargarla y guardá la conexión.',
            $conexion['mensaje'],
        );
        foreach (['portal', 'clave', 'empresa', 'certificado'] as $clave) {
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, $clave)['estado']);
        }
        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
        self::assertSame([], $escenario['diagnostico']->companies);
    }

    public function testTodoListoParaFacturarCuandoTodosLosControlesEstanOk(): void
    {
        $escenario = $this->escenario();
        $resultado = $this->caso($escenario)->execute($this->actor());
        $datos = $resultado->toArray();

        self::assertSame(ResultadoPruebaConexion::ESTADO_OK, $datos['estado']);
        self::assertSame('Todo listo para facturar', $datos['titulo']);
        self::assertSame('homologacion', $datos['ambiente']);
        self::assertSame('Homologación (pruebas)', $datos['ambiente_label']);
        self::assertSame(
            'No se emitió ninguna factura. La habilitación de cada punto de venta y tipo de comprobante la confirma ARCA al emitir.',
            $datos['nota'],
        );
        self::assertSame(
            ['conexion', 'portal', 'clave', 'empresa', 'certificado', 'emisor', 'alicuotas'],
            array_column($datos['controles'], 'clave'),
        );
        foreach ($datos['controles'] as $control) {
            self::assertSame(ControlPruebaConexion::OK, $control['estado'], $control['clave']);
            self::assertNotSame('', $control['mensaje']);
        }
        self::assertStringContainsString('20233472035', $this->control($resultado, 'certificado')['mensaje']);

        self::assertSame([7, 7], $escenario['diagnostico']->companies, 'Solo consulta la empresa del actor.');
        self::assertCount(1, $escenario['diagnostico']->referencias);
        self::assertStringStartsWith('prueba-conexion-', $escenario['diagnostico']->referencias[0]);
        self::assertGreaterThan(strlen('prueba-conexion-'), strlen($escenario['diagnostico']->referencias[0]));
        self::assertSame(1, $escenario['diagnostico']->parametrosCalls, 'Como mucho dos llamadas remotas.');
        self::assertSame(0, $escenario['settings']->guardados, 'La prueba no guarda nada.');
    }

    public function testClaveRechazadaDejaPortalOkYNoConsultaParametros(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::CLAVE_RECHAZADA,
            'Clave de API vencida',
        );

        $resultado = $this->caso($escenario)->execute($this->actor());

        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'portal')['estado']);
        $clave = $this->control($resultado, 'clave');
        self::assertSame(ControlPruebaConexion::ERROR, $clave['estado']);
        self::assertStringContainsString('Clave de API vencida', $clave['mensaje']);
        self::assertStringContainsString('Generá o activá una clave vigente', $clave['mensaje']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'empresa')['estado']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'certificado')['estado']);
        self::assertSame(0, $escenario['diagnostico']->parametrosCalls);
        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
        self::assertNull($resultado->nota);
    }

    public function testUrlEquivocadaNoSeInformaComoConexionCorrecta(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::URL_INVALIDA,
        );

        $resultado = $this->caso($escenario)->execute($this->actor());

        $portal = $this->control($resultado, 'portal');
        self::assertSame(ControlPruebaConexion::ERROR, $portal['estado']);
        self::assertSame('La dirección no corresponde al Portal Vogel. Revisá la URL base.', $portal['mensaje']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'clave')['estado']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'empresa')['estado']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'certificado')['estado']);
        self::assertSame(0, $escenario['diagnostico']->parametrosCalls);
        self::assertSame(ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
    }

    public function testPortalSinRespuestaYConErrorSeDistinguen(): void
    {
        $sinRespuesta = $this->escenario();
        $sinRespuesta['diagnostico']->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::SIN_RESPUESTA,
            'cURL error 28: timeout',
        );
        $resultado1 = $this->caso($sinRespuesta)->execute($this->actor());
        $mensaje1 = $this->control($resultado1, 'portal')['mensaje'];
        self::assertStringContainsString('no responde', $mensaje1);
        self::assertStringContainsString('cURL error 28: timeout', $mensaje1);

        $conError = $this->escenario();
        $conError['diagnostico']->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::ERROR_PORTAL,
            'HTTP 500: error interno',
        );
        $resultado2 = $this->caso($conError)->execute($this->actor());
        $mensaje2 = $this->control($resultado2, 'portal')['mensaje'];
        self::assertStringContainsString('respondió con un error', $mensaje2);
        self::assertStringContainsString('HTTP 500: error interno', $mensaje2);
        self::assertNotSame($mensaje1, $mensaje2);
    }

    /** @return iterable<string, array{0:string,1:string,2:?string,3:string,4:string}> */
    public static function casosDeParametros(): iterable
    {
        yield '200 CUIT distinto' => [
            ResultadoParametrosPortal::OK,
            '',
            '20233472035',
            ControlPruebaConexion::AVISO,
            'QR fiscal usaría otro CUIT',
        ];
        yield '200 sin CUIT guardado' => [
            ResultadoParametrosPortal::OK,
            '',
            null,
            ControlPruebaConexion::AVISO,
            'no tiene guardado el CUIT',
        ];
        yield '200 sin CUIT devuelto' => [
            ResultadoParametrosPortal::OK,
            '',
            '__null__',
            ControlPruebaConexion::AVISO,
            'no informó el CUIT',
        ];
        yield '400 produccion no habilitada' => [
            ResultadoParametrosPortal::EMPRESA_NO_HABILITADA,
            'Produccion ARCA no esta habilitada',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'Produccion ARCA no esta habilitada',
        ];
        yield '400 sin certificado activo' => [
            ResultadoParametrosPortal::SIN_CERTIFICADO,
            'No existe certificado fiscal activo para la empresa',
            '20233472035',
            ControlPruebaConexion::ERROR,
            'No existe certificado fiscal activo',
        ];
        yield '403 tipo de comprobante' => [
            ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA,
            'La clave no permite el tipo de comprobante solicitado',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'no permite consultar exportación',
        ];
        yield '422 ARCA no responde' => [
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
            'ARCA no respondió en el tiempo esperado',
            '20233472035',
            ControlPruebaConexion::AVISO,
            'ARCA no respondió en el tiempo esperado',
        ];
        yield '503 ARCA no disponible' => [
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
            'Servicio ARCA no disponible',
            '20233472035',
            ControlPruebaConexion::AVISO,
            'No afecta por sí solo a las facturas A, B y C',
        ];
        yield '400 desconocido' => [
            ResultadoParametrosPortal::RECHAZO_DESCONOCIDO,
            'Empresa bloqueada por el Portal',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'Empresa bloqueada por el Portal',
        ];
        yield '403 desconocido' => [
            ResultadoParametrosPortal::RECHAZO_DESCONOCIDO,
            'Permiso raro denegado',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'Permiso raro denegado',
        ];
        yield 'parametros sin respuesta' => [
            ResultadoParametrosPortal::SIN_RESPUESTA,
            'cURL error 28',
            '20233472035',
            ControlPruebaConexion::AVISO,
            'tardó demasiado',
        ];
        yield 'parametros error 502' => [
            ResultadoParametrosPortal::ERROR_PORTAL,
            'HTTP 502',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'error',
        ];
        yield 'parametros url invalida' => [
            ResultadoParametrosPortal::URL_INVALIDA,
            '',
            '20233472035',
            ControlPruebaConexion::SIN_COMPROBAR,
            'La dirección no corresponde al Portal Vogel. Revisá la URL base.',
        ];
    }

    /** @dataProvider casosDeParametros */
    public function testInterpretacionDeParametros(
        string $estadoParametros,
        string $detalle,
        ?string $cuitGuardado,
        string $estadoCertificadoEsperado,
        string $fragmentoEsperado,
    ): void {
        $escenario = $this->escenario('homologacion', $cuitGuardado === '__null__' ? '20233472035' : $cuitGuardado);
        $cuitDevuelto = match (true) {
            $estadoParametros !== ResultadoParametrosPortal::OK => null,
            $cuitGuardado === null => '20233472035',
            $cuitGuardado === '__null__' => null,
            default => '27999888777',
        };
        $escenario['diagnostico']->parametros = new ResultadoParametrosPortal(
            $estadoParametros,
            $detalle,
            $cuitDevuelto,
        );

        $resultado = $this->caso($escenario)->execute($this->actor());
        $empresa = $this->control($resultado, 'empresa');
        $certificado = $this->control($resultado, 'certificado');

        self::assertSame($estadoCertificadoEsperado, $certificado['estado']);
        self::assertStringContainsString($fragmentoEsperado, $certificado['mensaje'] . ' ' . $empresa['mensaje']);

        if ($estadoParametros === ResultadoParametrosPortal::SIN_RESPUESTA) {
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $empresa['estado']);
        } elseif (in_array($estadoParametros, [
            ResultadoParametrosPortal::OK,
            ResultadoParametrosPortal::SIN_CERTIFICADO,
            ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA,
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
        ], true)) {
            self::assertSame(ControlPruebaConexion::OK, $empresa['estado']);
        } else {
            self::assertSame(ControlPruebaConexion::ERROR, $empresa['estado']);
            self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $certificado['estado']);
        }

        $esperaAvisoGeneral = in_array($estadoParametros, [
            ResultadoParametrosPortal::OK,
            ResultadoParametrosPortal::EXPORTACION_NO_PERMITIDA,
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
            ResultadoParametrosPortal::SIN_RESPUESTA,
        ], true);
        self::assertSame($esperaAvisoGeneral ? ResultadoPruebaConexion::ESTADO_AVISO : ResultadoPruebaConexion::ESTADO_ERROR, $resultado->estado);
        if ($esperaAvisoGeneral) {
            self::assertSame('La conexión funciona, con observaciones', $resultado->titulo);
            self::assertSame(ResultadoPruebaConexion::NOTA, $resultado->nota);
        } else {
            self::assertSame('Hay algo que corregir', $resultado->titulo);
            self::assertNull($resultado->nota);
        }

        if ($estadoParametros === ResultadoParametrosPortal::CERTIFICADO_INCIERTO) {
            self::assertStringContainsString($detalle, $certificado['mensaje']);
            self::assertStringContainsString('No afecta por sí solo a las facturas A, B y C', $certificado['mensaje']);
        }

        self::assertSame(1, $escenario['diagnostico']->parametrosCalls);
    }

    public function testSinCuitPropioAunqueHayaUnCuitEnUnPaisEsAvisoDeCuitNoInformado(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->parametros = new ResultadoParametrosPortal(
            ResultadoParametrosPortal::OK,
            '',
            null,
        );

        $resultado = $this->caso($escenario)->execute($this->actor());

        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'empresa')['estado']);
        $certificado = $this->control($resultado, 'certificado');
        self::assertSame(ControlPruebaConexion::AVISO, $certificado['estado']);
        self::assertStringContainsString('no informó el CUIT', $certificado['mensaje']);
        self::assertSame(ResultadoPruebaConexion::ESTADO_AVISO, $resultado->estado);
    }

    public function testDemoraEnLaSegundaConsultaEsAvisoYNoUrlEquivocada(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->parametros = new ResultadoParametrosPortal(
            ResultadoParametrosPortal::SIN_RESPUESTA,
            'cURL error 28: Operation timed out',
        );

        $resultado = $this->caso($escenario)->execute($this->actor());
        $datos = $resultado->toArray();

        self::assertSame(ResultadoPruebaConexion::ESTADO_AVISO, $datos['estado']);
        self::assertSame('La conexión funciona, con observaciones', $datos['titulo']);
        self::assertSame(ResultadoPruebaConexion::NOTA, $datos['nota']);
        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'portal')['estado']);
        self::assertSame(ControlPruebaConexion::OK, $this->control($resultado, 'clave')['estado']);
        self::assertSame(ControlPruebaConexion::SIN_COMPROBAR, $this->control($resultado, 'empresa')['estado']);
        $certificado = $this->control($resultado, 'certificado');
        self::assertSame(ControlPruebaConexion::AVISO, $certificado['estado']);
        self::assertSame(
            'El Portal respondió, pero la consulta a ARCA tardó demasiado. Probá de nuevo en unos minutos.',
            $certificado['mensaje'],
        );
        self::assertStringNotContainsString(
            'URL',
            $this->control($resultado, 'empresa')['mensaje'] . ' ' . $certificado['mensaje'],
        );
        self::assertSame(1, $escenario['diagnostico']->parametrosCalls);
    }

    public function testEmisorYAlicuotasSeEvaluanSiempreAunqueFalleLoRemoto(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->verificacion = new ResultadoVerificacionPortal(ResultadoVerificacionPortal::URL_INVALIDA);
        $escenario['emisores']->emisor = null;
        $escenario['readModel']->alicuotas = [];

        $resultado = $this->caso($escenario)->execute($this->actor());

        $emisor = $this->control($resultado, 'emisor');
        self::assertSame(ControlPruebaConexion::ERROR, $emisor['estado']);
        self::assertStringContainsString('No hay datos del emisor fiscal', $emisor['mensaje']);
        $alicuotas = $this->control($resultado, 'alicuotas');
        self::assertSame(ControlPruebaConexion::ERROR, $alicuotas['estado']);
        self::assertStringContainsString('Cargá las alícuotas estándar', $alicuotas['mensaje']);
        self::assertSame(7, $escenario['readModel']->companyId);
    }

    public function testEmisorIncompletoYAlicuotasSinCodigoSonError(): void
    {
        $escenario = $this->escenario();
        $escenario['emisores']->emisor = new EmisorFiscal(
            cuit: '20233472035',
            razonSocial: '',
            nombreFantasia: null,
            domicilio: '',
            localidad: 'Oberá',
            provincia: 'Misiones',
            codigoPostal: '3360',
            condicionIvaId: 999,
        );
        $escenario['readModel']->alicuotas = [
            ['id' => 1, 'codigo_arca' => 0, 'nombre' => 'Sin código', 'porcentaje' => '10.500'],
        ];

        $resultado = $this->caso($escenario)->execute($this->actor());

        $emisor = $this->control($resultado, 'emisor');
        self::assertSame(ControlPruebaConexion::ERROR, $emisor['estado']);
        self::assertStringContainsString('razón social', $emisor['mensaje']);
        self::assertStringContainsString('domicilio', $emisor['mensaje']);
        self::assertStringContainsString('condición de IVA', $emisor['mensaje']);
        self::assertSame(ControlPruebaConexion::ERROR, $this->control($resultado, 'alicuotas')['estado']);
    }

    public function testLaClaveNuncaApareceAunqueElPortalLaDevuelva(): void
    {
        $escenario = $this->escenario();
        $escenario['diagnostico']->verificacion = new ResultadoVerificacionPortal(
            ResultadoVerificacionPortal::CLAVE_RECHAZADA,
            'La clave ' . self::CLAVE . ' está vencida',
        );

        $resultado = $this->caso($escenario)->execute($this->actor());
        $json = (string) json_encode($resultado->toArray());
        self::assertStringNotContainsString(self::CLAVE, $json);
        self::assertStringContainsString('***', $json);

        $escenario2 = $this->escenario();
        $escenario2['diagnostico']->parametros = new ResultadoParametrosPortal(
            ResultadoParametrosPortal::CERTIFICADO_INCIERTO,
            'ARCA rechazó la clave ' . self::CLAVE,
        );
        $resultado2 = $this->caso($escenario2)->execute($this->actor());
        $json2 = (string) json_encode($resultado2->toArray());
        self::assertStringNotContainsString(self::CLAVE, $json2);
    }
}

final class PruebaConexionFakeConnectionStore implements FacturacionConnectionStore
{
    public ?FacturacionConnection $conexion = null;

    /** @var list<int> */
    public array $companies = [];

    public function forCompany(int $companyId): ?FacturacionConnection
    {
        $this->companies[] = $companyId;

        return $this->conexion;
    }
}

final class PruebaConexionFakeSettings implements FacturacionConnectionSettings
{
    public ?ConexionFacturacionVista $vista = null;

    public int $guardados = 0;

    public function vista(int $companyId): ?ConexionFacturacionVista
    {
        return $this->vista;
    }

    public function guardar(int $companyId, ConexionFacturacionInput $input): void
    {
        $this->guardados++;
    }
}

final class PruebaConexionFakeDiagnostico implements DiagnosticoPortalFacturacion
{
    public ResultadoVerificacionPortal $verificacion;

    public ResultadoParametrosPortal $parametros;

    /** @var list<int> */
    public array $companies = [];

    /** @var list<string> */
    public array $referencias = [];

    public int $parametrosCalls = 0;

    public function __construct()
    {
        $this->verificacion = new ResultadoVerificacionPortal(ResultadoVerificacionPortal::CLAVE_VALIDA);
        $this->parametros = new ResultadoParametrosPortal(ResultadoParametrosPortal::OK);
    }

    public function verificarReferencia(int $companyId, string $referencia): ResultadoVerificacionPortal
    {
        $this->companies[] = $companyId;
        $this->referencias[] = $referencia;

        return $this->verificacion;
    }

    public function parametrosExportacion(int $companyId): ResultadoParametrosPortal
    {
        $this->companies[] = $companyId;
        $this->parametrosCalls++;

        return $this->parametros;
    }
}

final class PruebaConexionFakeEmisores implements EmisorFiscalReader
{
    public ?EmisorFiscal $emisor = null;

    public function find(int $companyId): ?EmisorFiscal
    {
        return $this->emisor;
    }
}

final class PruebaConexionFakeReadModel implements ComprobanteReadModel
{
    /** @var list<array{id:int,codigo_arca:int,nombre:string,porcentaje:string}> */
    public array $alicuotas = [];

    public ?int $companyId = null;

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 20, 'total' => 0, 'totalPages' => 1]];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return null;
    }

    public function searchClientes(int $companyId, string $term, int $limit = 20): array
    {
        return [];
    }

    public function cliente(int $companyId, int $clienteId): ?array
    {
        return null;
    }

    public function alicuotas(int $companyId): array
    {
        $this->companyId = $companyId;

        return $this->alicuotas;
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        return null;
    }
}
