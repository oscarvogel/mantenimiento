<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\DetalleComprobanteInput;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirComprobanteCommand;
use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\Comprobante;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\GuionArcaGateway;
use Tests\Support\Facturacion\InMemoryClienteFiscalReader;
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryEmisorFiscalReader;
use Tests\Support\Facturacion\InMemoryFacturacionConnectionStore;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class EmitirComprobanteTest extends TestCase
{
    public function testEmiteYGuardaLaAutorizacion(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(42, $resultado->numero);
        self::assertSame('74123456789012', $resultado->cae);
        self::assertSame('ref-1', $resultado->referenciaExterna);
        self::assertFalse($resultado->existente);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $arca->authorizeCalls);

        $enviado = $arca->authorizeCalls[0];
        self::assertSame('20123456789', $enviado->docNro);
        self::assertSame(80, $enviado->docTipo);
        self::assertSame(5, $enviado->condicionIvaReceptorId);
        self::assertSame('100.00', $enviado->impNeto);
        self::assertSame('21.00', $enviado->impIva);
        self::assertSame('121.00', $enviado->impTotal);

        $persistido = $repositorio->findForUpdate(7, $resultado->comprobanteId);
        self::assertNotNull($persistido);
        self::assertSame(Comprobante::AUTORIZADO, $persistido->estado());
        self::assertSame(42, $persistido->numero());
        self::assertCount(1, $persistido->historial());
    }

    public function testEnviaElCodigoDeArcaDeLaAlicuotaYNoElIdDeCatalogo(): void
    {
        [$caso, , $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $caso->execute($this->actor(), $this->comando(alicuotaId: 9, alicuotaCodigoArca: 5));

        $enviado = $arca->authorizeCalls[0];
        self::assertCount(1, $enviado->alicuotasIva);
        self::assertSame(5, $enviado->alicuotasIva[0]['id'], 'ARCA recibe el código del catálogo (21 % = 5), no el id interno (9).');
        self::assertSame('100.00', $enviado->alicuotasIva[0]['baseImponible']);
        self::assertSame('21.00', $enviado->alicuotasIva[0]['importe']);
    }

    public function testNoAutorizaSiLaAlicuotaNoTieneCodigoDeArca(): void
    {
        [$caso, , $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        try {
            $caso->execute($this->actor(), $this->comando(alicuotaId: 9, alicuotaCodigoArca: null));
            self::fail('Una alícuota sin código de ARCA no debe llegar a autorizarse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('código de ARCA', $exception->getMessage());
        }

        self::assertSame([], $arca->authorizeCalls);
    }

    public function testUnRechazoSeGuardaComoResultadoSinExcepcion(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->rechazado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::RECHAZADO, $resultado->estado);
        self::assertSame('100', $resultado->codigo);
        self::assertSame('Importe inválido', $resultado->mensaje);
        self::assertNull($resultado->numero);
        self::assertNull($resultado->cae);
        self::assertSame(1, $repositorio->count());

        $persistido = $repositorio->findForUpdate(7, $resultado->comprobanteId);
        self::assertSame(Comprobante::RECHAZADO, $persistido?->estado());
        self::assertCount(1, $persistido?->historial() ?? []);
        self::assertSame('100', $persistido?->ultimoEstado()?->codigo());
    }

    public function testLasObservacionesDelUsuarioSobrevivenAlRechazoYSuMensajeEsElDetalleDeArca(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->rechazado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando(observaciones: '<u>Conforme</u>'));

        self::assertSame('Importe inválido', $resultado->mensaje, 'El mensaje del resultado es el detalle de ARCA, no las observaciones.');

        $persistido = $repositorio->findForUpdate(7, $resultado->comprobanteId);
        self::assertSame('<u>Conforme</u>', $persistido?->observaciones());
        self::assertSame('Importe inválido', $persistido?->ultimoEstado()?->detalle());
    }

    public function testUnPendienteSeGuardaComoPendiente(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->pendiente('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $repositorio->all()[0]->historial());
    }

    public function testUnErrorDelPortalSeGuardaComoError(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->error('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::ERROR, $resultado->estado);
        self::assertSame('AFIP_NO_DISPONIBLE', $resultado->codigo);
        self::assertCount(1, $repositorio->all()[0]->historial());
    }

    public function testPortalCaidoConsultaLaReferenciaYResuelveLaAutorizacion(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $arca->encolarConsulta($this->autorizado('ref-1'));

        $resultado = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(42, $resultado->numero);
        self::assertCount(1, $arca->statusCalls);
        self::assertSame([7, 'ref-1'], $arca->statusCalls[0]);

        $persistido = $repositorio->findForUpdate(7, $resultado->comprobanteId);
        self::assertCount(2, $persistido?->historial() ?? []);
        self::assertSame(Comprobante::PENDIENTE, $persistido?->historial()[0]->estado());
        self::assertSame(Comprobante::AUTORIZADO, $persistido?->historial()[1]->estado());
    }

    public function testPortalCaidoYConsultaCaidaDejaElEstadoInciertoYBloqueaLaReemision(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $arca->encolarConsulta(new ArcaUnavailableException('timeout'));

        $primero = $caso->execute($this->actor(), $this->comando());

        self::assertSame(Comprobante::PENDIENTE, $primero->estado);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $repositorio->all()[0]->historial());

        $segundo = $caso->execute($this->actor(), $this->comando());

        self::assertTrue($segundo->existente);
        self::assertSame(Comprobante::PENDIENTE, $segundo->estado);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $arca->authorizeCalls);
        self::assertCount(1, $arca->statusCalls);
    }

    public function testSoloConErrorConfirmadoSeReemiteConOtraReferencia(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $arca->encolarConsulta($this->error('ref-1'));

        $primero = $caso->execute($this->actor(), $this->comando('ref-1'));

        self::assertSame(Comprobante::ERROR, $primero->estado);

        $misma = $caso->execute($this->actor(), $this->comando('ref-1'));

        self::assertTrue($misma->existente);
        self::assertSame(Comprobante::ERROR, $misma->estado);
        self::assertCount(1, $arca->authorizeCalls);

        $arca->encolarAutorizacion($this->autorizado('ref-2'));
        $nueva = $caso->execute($this->actor(), $this->comando('ref-2'));

        self::assertFalse($nueva->existente);
        self::assertSame(Comprobante::AUTORIZADO, $nueva->estado);
        self::assertSame(2, $repositorio->count());
        self::assertCount(2, $arca->authorizeCalls);
    }

    public function testDosEmisionesConLaMismaReferenciaDejanUnSoloComprobante(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $primero = $caso->execute($this->actor(), $this->comando('ref-1'));
        $segundo = $caso->execute($this->actor(), $this->comando('ref-1'));

        self::assertFalse($primero->existente);
        self::assertTrue($segundo->existente);
        self::assertSame($primero->comprobanteId, $segundo->comprobanteId);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $arca->authorizeCalls);
    }

    public function testAceptaUnCuitConGuiones(): void
    {
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, $this->cliente(doc: '20-12345678-9'));
        [$caso, , $arca] = $this->armar(clientes: $clientes);
        $arca->encolarAutorizacion($this->autorizado('ref-1'));

        $caso->execute($this->actor(), $this->comando());

        self::assertSame('20123456789', $arca->authorizeCalls[0]->docNro);
    }

    public function testRechazaUnCuitDeDiezDigitosYNoPersisteElBorrador(): void
    {
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, $this->cliente(doc: '2012345678'));
        [$caso, $repositorio, $arca] = $this->armar(clientes: $clientes);

        try {
            $caso->execute($this->actor(), $this->comando());
            self::fail('Un CUIT de diez dígitos no puede ser receptor.');
        } catch (DomainException) {
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame(0, $repositorio->count());
        }
    }

    public function testRechazaUnClienteSinCondicionDeIva(): void
    {
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, $this->cliente(iva: null));
        [$caso, $repositorio, $arca] = $this->armar(clientes: $clientes);

        try {
            $caso->execute($this->actor(), $this->comando());
            self::fail('Un cliente sin condición de IVA no puede ser receptor.');
        } catch (DomainException) {
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame(0, $repositorio->count());
        }
    }

    public function testNoResuelveUnClienteDeOtraEmpresa(): void
    {
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(8, $this->cliente());
        [$caso, $repositorio, $arca] = $this->armar(clientes: $clientes);

        try {
            $caso->execute($this->actor(7), $this->comando());
            self::fail('Un cliente de otra empresa no se resuelve.');
        } catch (DomainException) {
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame(0, $repositorio->count());
        }
    }

    public function testUnSuperadministradorSinEmpresaNoEmite(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();
        $superadmin = new ActorContext(1, null, true, true, ['Superadministrador'], [], []);

        try {
            $caso->execute($superadmin, $this->comando());
            self::fail('Un superadministrador global no emite en nombre de una empresa.');
        } catch (DomainException) {
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame(0, $repositorio->count());
        }
    }

    public function testGuardaElSnapshotFiscalDelEmisorAlCrearElBorrador(): void
    {
        $emisores = new InMemoryEmisorFiscalReader();
        $emisores->registrar(7, new EmisorFiscal(
            cuit: '23280597864',
            razonSocial: 'PAWLUK DUBLIN, MARIELA ELISA',
            nombreFantasia: 'TSA',
            domicilio: 'Concepción del Uruguay 2064',
            localidad: 'Oberá',
            provincia: 'Misiones',
            codigoPostal: '3360',
            condicionIvaId: 1,
            ingresosBrutos: '9146718849',
            inicioActividades: '2009-07-01',
        ));
        $conexiones = new InMemoryFacturacionConnectionStore();
        $conexiones->registrar(7, new FacturacionConnection(
            'https://portal.example.test',
            'homologacion',
            'clave-de-prueba',
            60,
            '20233472035',
        ));

        [$caso, $repositorio, $arca] = $this->armar(emisores: $emisores, conexiones: $conexiones);
        $arca->encolarAutorizacion($this->autorizado('ref-snapshot'));

        $resultado = $caso->execute($this->actor(), $this->comando('ref-snapshot'));

        self::assertSame([
            'emisor_cuit' => '23280597864',
            'emisor_razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'emisor_domicilio' => 'Concepción del Uruguay 2064',
            'emisor_condicion_iva_id' => 1,
            'emisor_ingresos_brutos' => '9146718849',
            'emisor_inicio_actividades' => '2009-07-01',
            'emisor_cuit_certificado' => '20233472035',
        ], $repositorio->snapshotFor($resultado->comprobanteId));
    }

    public function testSinDatosDelEmisorLaEmisionNoSeBloquea(): void
    {
        [$caso, $repositorio, $arca] = $this->armar(
            emisores: new InMemoryEmisorFiscalReader(),
            conexiones: new InMemoryFacturacionConnectionStore(),
        );
        $arca->encolarAutorizacion($this->autorizado('ref-sin-emisor'));

        $resultado = $caso->execute($this->actor(), $this->comando('ref-sin-emisor'));

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame([], $repositorio->snapshotFor($resultado->comprobanteId));
    }

    public function testUnConceptoServicioSinLasTresFechasFallaAntesDelPortal(): void
    {
        [$caso, $repositorio, $arca] = $this->armar();

        try {
            $caso->execute($this->actor(), $this->comando('ref-servicio-sin-fechas', concepto: 2));
            self::fail('Un comprobante de servicios sin período no se emite.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('desde cuándo', $exception->getMessage());
            self::assertCount(0, $arca->authorizeCalls);
            self::assertSame(0, $repositorio->count());
        }
    }

    public function testUnConceptoServicioLlevaElPeriodoYElVencimientoAlPortal(): void
    {
        [$caso, , $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-servicio'));

        $resultado = $caso->execute($this->actor(), $this->comando(
            referencia: 'ref-servicio',
            concepto: 2,
            desde: new DateTimeImmutable('2026-12-01'),
            hasta: new DateTimeImmutable('2026-12-31'),
            vencimientoPago: new DateTimeImmutable('2027-01-15'),
        ));

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        $enviado = $arca->authorizeCalls[0];
        self::assertSame(2, $enviado->concepto);
        self::assertSame('2026-12-01', $enviado->fechaServicioDesde?->format('Y-m-d'));
        self::assertSame('2026-12-31', $enviado->fechaServicioHasta?->format('Y-m-d'));
        self::assertSame('2027-01-15', $enviado->fechaVencimientoPago?->format('Y-m-d'));
    }

    public function testUnConceptoProductosDescartaLasFechasDeServicio(): void
    {
        [$caso, , $arca] = $this->armar();
        $arca->encolarAutorizacion($this->autorizado('ref-producto'));

        $caso->execute($this->actor(), $this->comando(
            referencia: 'ref-producto',
            concepto: 1,
            desde: new DateTimeImmutable('2026-12-01'),
            hasta: new DateTimeImmutable('2026-12-31'),
            vencimientoPago: new DateTimeImmutable('2027-01-15'),
        ));

        $enviado = $arca->authorizeCalls[0];
        self::assertSame(1, $enviado->concepto);
        self::assertNull($enviado->fechaServicioDesde);
        self::assertNull($enviado->fechaServicioHasta);
        self::assertNull($enviado->fechaVencimientoPago);
    }

    /**
     * @return array{EmitirComprobante, InMemoryComprobanteRepository, GuionArcaGateway}
     */
    private function armar(
        ?GuionArcaGateway $arca = null,
        ?InMemoryClienteFiscalReader $clientes = null,
        ?InMemoryComprobanteRepository $repositorio = null,
        ?InMemoryEmisorFiscalReader $emisores = null,
        ?InMemoryFacturacionConnectionStore $conexiones = null,
    ): array {
        $repositorio ??= new InMemoryComprobanteRepository();
        $arca ??= new GuionArcaGateway();

        if ($clientes === null) {
            $clientes = new InMemoryClienteFiscalReader();
            $clientes->registrar(7, $this->cliente());
        }

        $caso = new EmitirComprobante(
            $repositorio,
            $clientes,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable('2026-12-11 10:00:00')),
            $arca,
            new AplicadorResultadoArca(),
            $emisores,
            $conexiones,
        );

        return [$caso, $repositorio, $arca];
    }

    private function actor(int $companyId = 7): ActorContext
    {
        return new ActorContext(1, $companyId, false, true, ['Administrador'], [], []);
    }

    private function cliente(
        int $id = 5,
        string $doc = '20123456789',
        int $tipo = 80,
        ?int $iva = 5,
    ): ClienteFiscal {
        return new ClienteFiscal($id, 'Cliente de prueba', $doc, $tipo, $iva);
    }

    private function comando(
        string $referencia = 'ref-1',
        int $clienteId = 5,
        int $concepto = 1,
        ?DateTimeImmutable $desde = null,
        ?DateTimeImmutable $hasta = null,
        ?DateTimeImmutable $vencimientoPago = null,
        int $alicuotaId = 5,
        ?int $alicuotaCodigoArca = 5,
        ?string $observaciones = null,
    ): EmitirComprobanteCommand {
        return new EmitirComprobanteCommand(
            clienteId: $clienteId,
            tipoComprobante: 6,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-11'),
            referenciaExterna: $referencia,
            renglones: [
                new DetalleComprobanteInput(
                    'Servicio de mantenimiento',
                    '1.0000',
                    '100.0000',
                    $alicuotaId,
                    '21.000',
                    alicuotaIvaCodigoArca: $alicuotaCodigoArca,
                ),
            ],
            concepto: $concepto,
            fechaServicioDesde: $desde,
            fechaServicioHasta: $hasta,
            fechaVencimientoPago: $vencimientoPago,
            observaciones: $observaciones,
        );
    }

    private function autorizado(string $referencia, int $numero = 42): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: true,
            cae: '74123456789012',
            caeVencimiento: new DateTimeImmutable('2027-01-01'),
            estado: AutorizacionResult::ESTADO_AUTORIZADO,
            numero: $numero,
            referenciaExterna: $referencia,
        );
    }

    private function rechazado(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: '100',
            mensaje: 'Importe inválido',
            estado: AutorizacionResult::ESTADO_RECHAZADO,
            referenciaExterna: $referencia,
        );
    }

    private function pendiente(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            mensaje: 'El comprobante está pendiente de procesamiento.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        );
    }

    private function error(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: 'AFIP_NO_DISPONIBLE',
            mensaje: 'El portal no pudo comunicarse con ARCA.',
            estado: AutorizacionResult::ESTADO_ERROR,
            referenciaExterna: $referencia,
        );
    }
}
