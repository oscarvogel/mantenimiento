<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use App\Application\Facturacion\DetalleComprobanteInput;
use App\Application\Facturacion\EmitirComprobante;
use App\Application\Facturacion\EmitirComprobanteCommand;
use App\Application\Facturacion\ExportacionInput;
use App\Application\Facturacion\ReintentarEmisionComprobante;
use App\Application\Identity\ActorContext;
use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\ReferenciaExterna;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Facturacion\GuionArcaGateway;
use Tests\Support\Facturacion\InMemoryAuditTrail;
use Tests\Support\Facturacion\InMemoryClienteFiscalReader;
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryComprobanteViajeRepository;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class ReintentarEmisionComprobanteTest extends TestCase
{
    public function testPendienteNoRecibidoSeReintentaConLaMismaReferenciaYUnaSolaAutorizacion(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->noRecibida('ref-1'));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(42, $resultado->numero);
        self::assertCount(1, $arca->statusCalls);
        self::assertSame([7, 'ref-1'], $arca->statusCalls[0]);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertSame('ref-1', $arca->authorizeCalls[0]->externalReference);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $auditoria->entries);
        self::assertSame(AuditAction::FACTURACION_EMISION_REINTENTADA, $auditoria->entries[0]->action);
        self::assertSame('ref-1', $auditoria->entries[0]->after['referencia'] ?? null);
        self::assertSame('NO_RECIBIDA', $auditoria->entries[0]->after['codigo_previo'] ?? null);
        self::assertSame(0, $vinculos->liberaciones);
    }

    public function testSiLaConsultaYaDevuelveAutorizadoNoLlamaAuthorize(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->autorizado('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(0, $arca->authorizeCalls);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(
            Comprobante::AUTORIZADO,
            $repositorio->findForUpdate(7, $id)?->estado(),
        );
    }

    public function testEmisionInciertaConNumeroSiguePendienteYNoLiberaTramos(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->incierta('ref-1'));
        $arca->encolarAutorizacion($this->incierta('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertSame(1, count($vinculos->links()));
        self::assertSame(
            AutorizacionResult::CODIGO_EMISION_INCIERTA,
            $repositorio->findForUpdate(7, $id)?->ultimoEstado()?->codigo(),
        );
    }

    public function testEnProcesoNoLlamaAuthorizeNiLibera(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        // Cinco minutos desde la creación: todavía está dentro de la espera.
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:15:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendienteCodigo('ref-1', AutorizacionResult::CODIGO_EMISION_EN_PROCESO));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_EN_PROCESO, $resultado->codigo);
        self::assertStringContainsString('todavía se está procesando', (string) $resultado->mensaje);
        self::assertStringContainsString('Esperá', (string) $resultado->mensaje);
        self::assertCount(0, $arca->authorizeCalls);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
    }

    public function testEnProcesoConMasDeDiezMinutosReenviaUnaVezConLaMismaReferencia(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:09:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendienteCodigo('ref-1', AutorizacionResult::CODIGO_EMISION_EN_PROCESO));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $arca->statusCalls);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertSame('ref-1', $arca->authorizeCalls[0]->externalReference);
        self::assertCount(1, $auditoria->entries);
        self::assertSame(AuditAction::FACTURACION_EMISION_REINTENTADA, $auditoria->entries[0]->action);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_EN_PROCESO, $auditoria->entries[0]->after['codigo_previo'] ?? null);
        self::assertSame(0, $vinculos->liberaciones);
    }

    public function testPendienteSinCodigoConMasDeDiezMinutosReenviaUnaVez(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:09:00');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta(new AutorizacionResult(
            aprobado: false,
            mensaje: 'El portal todavía está procesando el comprobante.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: 'ref-1',
        ));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertSame('ref-1', $arca->authorizeCalls[0]->externalReference);
    }

    public function testSiElPortalResponde409SiguePendienteConLosTramosReservados(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:09:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendienteCodigo('ref-1', AutorizacionResult::CODIGO_EMISION_EN_PROCESO));
        $arca->encolarAutorizacion($this->respuesta409('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_EN_PROCESO, $resultado->codigo);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertCount(1, $auditoria->entries);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
        self::assertSame(
            AutorizacionResult::CODIGO_EMISION_EN_PROCESO,
            $repositorio->findForUpdate(7, $id)?->ultimoEstado()?->codigo(),
        );
    }

    public function testReferenciaInconsistenteNoReenviaAunquePasaronLosDiezMinutos(): void
    {
        foreach ([
            AutorizacionResult::CODIGO_REFERENCIA_INCONSISTENTE,
            mb_substr(AutorizacionResult::CODIGO_REFERENCIA_INCONSISTENTE, 0, 20),
        ] as $indice => $codigo) {
            $repositorio = new InMemoryComprobanteRepository();
            $id = $this->sembrarPendiente($repositorio, 'ref-' . $indice, '2026-12-11 10:00:00');
            $vinculos = new InMemoryComprobanteViajeRepository();
            $vinculos->sembrar(7, $id, 10);
            $auditoria = new InMemoryAuditTrail();
            $arca = new GuionArcaGateway();
            $arca->encolarConsulta($this->pendienteCodigo('ref-' . $indice, $codigo));
            $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

            $resultado = $caso->execute($this->actor(), $id);

            self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
            self::assertSame(mb_substr($codigo, 0, 20), $resultado->codigo);
            self::assertCount(0, $arca->authorizeCalls);
            self::assertCount(0, $auditoria->entries);
            self::assertSame(0, $vinculos->liberaciones);
            self::assertCount(1, $vinculos->links());
        }
    }

    public function testPortalCaidoNoLlamaAuthorizeNiLiberaYDejaNovedad(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta(new ArcaUnavailableException('portal caido'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(2, $repositorio->findForUpdate(7, $id)?->historial() ?? []);
    }

    public function testConfiguracionInvalidaSeRelanzaSinLiberarNiDescartar(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta(new ArcaConfigurationException('ambiente distinto'));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        try {
            $caso->execute($this->actor(), $id);
            self::fail('La configuración inválida debía relanzarse.');
        } catch (ArcaConfigurationException $exception) {
            self::assertStringContainsString('ambiente', $exception->getMessage());
        }

        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testAuditoriaFallidaNoEnviaAuthorize(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $auditoria = new InMemoryAuditTrail();
        $auditoria->falla = true;
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->noRecibida('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(), $id);
            self::fail('La auditoría fallida debía interrumpir el reintento.');
        } catch (RuntimeException) {
            // Esperado.
        }

        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testRechazadoLiberaTramosEnLaMismaTransaccion(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->noRecibida('ref-1'));
        $arca->encolarAutorizacion(new AutorizacionResult(
            aprobado: false,
            codigo: '10016',
            mensaje: 'Rechazado por ARCA',
            estado: AutorizacionResult::ESTADO_RECHAZADO,
            referenciaExterna: 'ref-1',
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::RECHAZADO, $resultado->estado);
        self::assertSame(1, $vinculos->liberaciones);
        self::assertSame([], $vinculos->links());
    }

    public function testDosReintentosSeguidosNoDuplicanComprobanteNiCambianUnResultadoDefinitivo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->noRecibida('ref-1'));
        $arca->encolarAutorizacion($this->autorizado('ref-1'));
        $caso = $this->armar($repositorio, $arca, $auditoria);

        $primero = $caso->execute($this->actor(), $id);
        $segundo = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $primero->estado);
        self::assertSame(Comprobante::AUTORIZADO, $segundo->estado);
        self::assertSame($primero->numero, $segundo->numero);
        self::assertSame(1, $repositorio->count());
        self::assertCount(1, $arca->statusCalls);
        self::assertCount(1, $arca->authorizeCalls);
        self::assertCount(1, $auditoria->entries);
    }

    public function testOtraEmpresaEsRechazadaSinLlamarAlPortal(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(8), $id);
            self::fail('Otra empresa no puede reintentar el comprobante.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no pertenece a la empresa', $exception->getMessage());
        }

        self::assertCount(0, $arca->statusCalls);
        self::assertCount(0, $arca->authorizeCalls);
    }

    public function testSinPermisoEsRechazado(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(7, []), $id);
            self::fail('Sin permiso no se reintenta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('No tenés permiso', $exception->getMessage());
        }

        self::assertCount(0, $arca->statusCalls);
        self::assertCount(0, $arca->authorizeCalls);
    }

    /**
     * @dataProvider comprobantesParaReenvio
     */
    public function testElPedidoReenviadoEsIgualAlOriginal(int $tipoComprobante, string $referencia): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $arca = new GuionArcaGateway();
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, $tipoComprobante === 19
            ? $this->clienteExterior()
            : new ClienteFiscal(5, 'Cliente de prueba', '20123456789', 80, 5));
        $clock = new RelojFacturacionFijo(new DateTimeImmutable('2026-12-11 10:00:00'));
        $aplicador = new AplicadorResultadoArca();

        $emisor = new EmitirComprobante(
            $repositorio,
            $clientes,
            new InmediataFacturacionUnitOfWork(),
            $clock,
            $arca,
            $aplicador,
        );

        // La emisión original queda PENDIENTE (portal caído) para que el
        // reintento sea posible.
        $arca->encolarAutorizacion(new ArcaUnavailableException('timeout'));
        $arca->encolarConsulta(new ArcaUnavailableException('timeout'));
        $resumen = $emisor->execute($this->actor(), $this->comando($tipoComprobante, $referencia));

        self::assertSame(Comprobante::PENDIENTE, $resumen->estado);
        $original = $arca->authorizeCalls[0];

        $auditoria = new InMemoryAuditTrail();
        $reintento = new ReintentarEmisionComprobante(
            $repositorio,
            $clientes,
            new InmediataFacturacionUnitOfWork(),
            $clock,
            $arca,
            $aplicador,
            $auditoria,
        );

        $arca->encolarConsulta(new AutorizacionResult(
            aprobado: false,
            codigo: AutorizacionResult::CODIGO_NO_RECIBIDA,
            mensaje: 'No recibida',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        ));
        $arca->encolarAutorizacion($this->autorizado($referencia));

        $resultado = $reintento->execute($this->actor(), $resumen->comprobanteId);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(2, $arca->authorizeCalls);
        self::assertEquals($original, $arca->authorizeCalls[1]);
    }

    /** @return iterable<string, array{0:int, 1:string}> */
    public static function comprobantesParaReenvio(): iterable
    {
        yield 'Factura A' => [1, 'reenvio-a'];
        yield 'Factura B' => [6, 'reenvio-b'];
        yield 'Factura C' => [11, 'reenvio-c'];
        yield 'Factura E' => [19, 'reenvio-e'];
    }

    /** @return array{EmitirComprobanteCommand} */
    private function comando(int $tipo, string $referencia): EmitirComprobanteCommand
    {
        if ($tipo === 19) {
            return new EmitirComprobanteCommand(
                clienteId: 5,
                tipoComprobante: 19,
                puntoVenta: 1,
                fecha: new DateTimeImmutable('2026-12-11'),
                referenciaExterna: $referencia,
                renglones: [
                    new DetalleComprobanteInput(
                        'Servicio exportado',
                        '1.0000',
                        '100.0000',
                        null,
                        '0.000',
                        alicuotaIvaCodigoArca: 3,
                        umed: 1,
                        codigoExportacion: 'COD-1',
                    ),
                ],
                concepto: 1,
                moneda: 'DOL',
                cotizacion: '1191.7390',
                exportacion: new ExportacionInput(
                    tipoExpo: 1,
                    formaPago: '1',
                    incoterms: 'FOB',
                    incotermsDs: 'Puerto',
                ),
            );
        }

        return new EmitirComprobanteCommand(
            clienteId: 5,
            tipoComprobante: $tipo,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-11'),
            referenciaExterna: $referencia,
            renglones: [
                new DetalleComprobanteInput(
                    'Servicio de mantenimiento',
                    '1.0000',
                    '100.0000',
                    5,
                    '21.000',
                    alicuotaIvaCodigoArca: 5,
                ),
            ],
            concepto: 1,
        );
    }

    private function armar(
        InMemoryComprobanteRepository $repositorio,
        GuionArcaGateway $arca,
        InMemoryAuditTrail $auditoria,
        ?InMemoryComprobanteViajeRepository $vinculos = null,
    ): ReintentarEmisionComprobante {
        $clientes = new InMemoryClienteFiscalReader();
        $clientes->registrar(7, new ClienteFiscal(5, 'Cliente de prueba', '20123456789', 80, 5));

        return new ReintentarEmisionComprobante(
            $repositorio,
            $clientes,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable('2026-12-11 10:20:00')),
            $arca,
            new AplicadorResultadoArca(),
            $auditoria,
            $vinculos,
        );
    }

    private function sembrarPendiente(
        InMemoryComprobanteRepository $repositorio,
        string $referencia,
        string $fecha = '2026-12-11 10:00:00',
    ): int {
        $renglon = new DetalleComprobante(
            1,
            'Servicio de mantenimiento',
            Cantidad::desdeString('1.0000'),
            PrecioUnitario::desdeString('100.0000'),
            new AlicuotaIva(5, '21.000', 5),
        );
        $comprobante = Comprobante::crearBorrador(
            7,
            5,
            6,
            1,
            ReferenciaExterna::desde($referencia),
            new DateTimeImmutable('2026-12-11'),
            1,
            [$renglon],
        );
        $id = $repositorio->createDraft($comprobante);
        $comprobante->marcarPendiente(null, 'Enviado a ARCA: esperando la respuesta.', new DateTimeImmutable($fecha));
        $repositorio->save($comprobante);

        return $id;
    }

    /** @param list<string> $permissions */
    private function actor(int $companyId = 7, ?array $permissions = null): ActorContext
    {
        return new ActorContext(1, $companyId, false, true, ['Administrador'], $permissions ?? ['facturacion.emitir'], []);
    }

    private function clienteExterior(): ClienteFiscal
    {
        return new ClienteFiscal(
            5,
            'Exportadora Sur SRL',
            null,
            null,
            9,
            '200',
            'Paraguay',
            'Avda. Mariscal López 1234',
            null,
            '800123456',
        );
    }

    private function autorizado(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: true,
            cae: '74123456789012',
            caeVencimiento: new DateTimeImmutable('2027-01-01'),
            estado: AutorizacionResult::ESTADO_AUTORIZADO,
            numero: 42,
            referenciaExterna: $referencia,
        );
    }

    private function noRecibida(string $referencia): AutorizacionResult
    {
        return $this->pendienteCodigo($referencia, AutorizacionResult::CODIGO_NO_RECIBIDA);
    }

    private function incierta(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: AutorizacionResult::CODIGO_EMISION_INCIERTA,
            mensaje: 'El portal informó un error con un número reservado.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        );
    }

    private function pendienteCodigo(string $referencia, string $codigo): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: $codigo,
            mensaje: 'El comprobante está pendiente.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        );
    }

    private function respuesta409(string $referencia): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: AutorizacionResult::CODIGO_EMISION_EN_PROCESO,
            mensaje: 'El portal ya está procesando un comprobante con esta referencia.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: $referencia,
        );
    }
}
