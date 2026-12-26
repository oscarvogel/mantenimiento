<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Audit\AuditAction;
use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\DescartarComprobantePendiente;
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
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryComprobanteViajeRepository;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class DescartarComprobantePendienteTest extends TestCase
{
    private const MOTIVO = 'Se cargó dos veces el mismo viaje.';

    public function testDescartaNoRecibidaDespuesDeDiezMinutosDejaHistorialAuditoriaYLiberaTramo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->resultado(
            AutorizacionResult::ESTADO_PENDIENTE,
            AutorizacionResult::CODIGO_NO_RECIBIDA,
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id, self::MOTIVO);

        self::assertSame(Comprobante::ERROR, $resultado->estado);
        self::assertSame(AutorizacionResult::CODIGO_DESCARTADO, $resultado->codigo);
        self::assertSame(self::MOTIVO, $resultado->mensaje);
        self::assertCount(0, $arca->authorizeCalls);
        self::assertSame(1, $repositorio->count(), 'El comprobante no se borra.');
        self::assertSame(1, $vinculos->liberaciones);
        self::assertSame([], $vinculos->links());

        $persistido = $repositorio->findForUpdate(7, $id);
        self::assertSame(Comprobante::ERROR, $persistido?->estado());
        self::assertSame(AutorizacionResult::CODIGO_DESCARTADO, $persistido?->ultimoEstado()?->codigo());
        self::assertSame(self::MOTIVO, $persistido?->ultimoEstado()?->detalle());
        self::assertCount(2, $persistido?->historial() ?? []);

        self::assertCount(1, $auditoria->entries);
        $entrada = $auditoria->entries[0];
        self::assertSame(AuditAction::FACTURACION_COMPROBANTE_DESCARTADO, $entrada->action);
        self::assertSame(self::MOTIVO, $entrada->reason);
        self::assertSame('PENDIENTE', $entrada->before['estado'] ?? null);
        self::assertSame(Comprobante::ERROR, $entrada->after['estado'] ?? null);
        self::assertSame(AutorizacionResult::CODIGO_DESCARTADO, $entrada->after['codigo'] ?? null);
    }

    public function testRechazaAntesDeLosDiezMinutosSinConsultarElPortal(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria, null, '2026-12-11 10:10:00');

        try {
            $caso->execute($this->actor(), $id, self::MOTIVO);
            self::fail('No se descarta antes de diez minutos.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('menos de 10 minutos', $exception->getMessage());
        }

        self::assertCount(0, $arca->statusCalls);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testRechazaMotivoCortoOSinMotivo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria);

        foreach (['', '   ', 'abc'] as $motivo) {
            try {
                $caso->execute($this->actor(), $id, $motivo);
                self::fail('Un motivo de menos de 5 caracteres no descarta.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('al menos 5 caracteres', $exception->getMessage());
            }
        }

        self::assertCount(0, $arca->statusCalls);
        self::assertCount(0, $auditoria->entries);

        try {
            $caso->execute($this->actor(), $id, str_repeat('a', 256));
            self::fail('Un motivo de más de 255 caracteres no descarta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('255', $exception->getMessage());
        }
    }

    public function testNoDescartaConEmisionInciertaYExplicaPorQue(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->resultado(
            AutorizacionResult::ESTADO_PENDIENTE,
            AutorizacionResult::CODIGO_EMISION_INCIERTA,
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        try {
            $caso->execute($this->actor(), $id, self::MOTIVO);
            self::fail('Con emisión incierta no se descarta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ARCA pudo haber autorizado', $exception->getMessage());
        }

        self::assertCount(0, $auditoria->entries);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testNoDescartaConElPortalEnProceso(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->resultado(
            AutorizacionResult::ESTADO_PENDIENTE,
            AutorizacionResult::CODIGO_EMISION_EN_PROCESO,
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(), $id, self::MOTIVO);
            self::fail('Con el portal procesando no se descarta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('procesando', $exception->getMessage());
        }

        self::assertCount(0, $auditoria->entries);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testNoDescartaSiElPortalEstaCaidoOConConfiguracionInvalida(): void
    {
        foreach ([
            [new ArcaUnavailableException('portal caido'), 'no respondió'],
            [new ArcaConfigurationException('ambiente distinto'), 'configuración'],
        ] as $indice => [$falla, $esperado]) {
            $repositorio = new InMemoryComprobanteRepository();
            $id = $this->sembrarPendiente($repositorio, 'ref-' . $indice, '2026-12-11 10:00:00');
            $vinculos = new InMemoryComprobanteViajeRepository();
            $vinculos->sembrar(7, $id, 10);
            $auditoria = new InMemoryAuditTrail();
            $arca = new GuionArcaGateway();
            $arca->encolarConsulta($falla);
            $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

            try {
                $caso->execute($this->actor(), $id, self::MOTIVO);
                self::fail('Sin confirmación del portal no se descarta.');
            } catch (DomainException $exception) {
                self::assertStringContainsString($esperado, $exception->getMessage());
            }

            self::assertCount(0, $auditoria->entries);
            self::assertSame(0, $vinculos->liberaciones);
            self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
        }
    }

    public function testSiElPortalYaTieneResultadoDefinitivoSeAplicaSinDescartar(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta(new AutorizacionResult(
            aprobado: true,
            cae: '74123456789012',
            caeVencimiento: new DateTimeImmutable('2027-01-01'),
            estado: AutorizacionResult::ESTADO_AUTORIZADO,
            numero: 42,
            referenciaExterna: 'ref-1',
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id, self::MOTIVO);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
    }

    public function testSiElPortalYaTieneErrorDefinitivoSeAplicaYLiberaSinDescartar(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->resultado(
            AutorizacionResult::ESTADO_ERROR,
            'AFIP_NO_DISPONIBLE',
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        $resultado = $caso->execute($this->actor(), $id, self::MOTIVO);

        self::assertSame(Comprobante::ERROR, $resultado->estado);
        self::assertSame('AFIP_NO_DISPONIBLE', $resultado->codigo);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(1, $vinculos->liberaciones);
    }

    public function testSoloSeDescartaUnPendiente(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $comprobante = $repositorio->findForUpdate(7, $id);
        $comprobante->autorizar(42, 'CAE-1', new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2026-12-11 10:01:00'));
        $repositorio->save($comprobante);
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(), $id, self::MOTIVO);
            self::fail('Un autorizado no se descarta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('pendiente', $exception->getMessage());
        }

        self::assertCount(0, $arca->statusCalls);
    }

    public function testOtraEmpresaYsinPermisoSonRechazados(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $auditoria = new InMemoryAuditTrail();
        $arca = new GuionArcaGateway();
        $caso = $this->armar($repositorio, $arca, $auditoria);

        try {
            $caso->execute($this->actor(8), $id, self::MOTIVO);
            self::fail('Otra empresa no descarta el comprobante.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no pertenece a la empresa', $exception->getMessage());
        }

        try {
            $caso->execute($this->actor(7, []), $id, self::MOTIVO);
            self::fail('Sin permiso no se descarta.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('No tenés permiso', $exception->getMessage());
        }

        self::assertCount(0, $arca->statusCalls);
        self::assertCount(0, $auditoria->entries);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    public function testAuditoriaFallidaNoDescartaNiLibera(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $this->sembrarPendiente($repositorio, 'ref-1', '2026-12-11 10:00:00');
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 10);
        $auditoria = new InMemoryAuditTrail();
        $auditoria->falla = true;
        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->resultado(
            AutorizacionResult::ESTADO_PENDIENTE,
            AutorizacionResult::CODIGO_NO_RECIBIDA,
        ));
        $caso = $this->armar($repositorio, $arca, $auditoria, $vinculos);

        try {
            $caso->execute($this->actor(), $id, self::MOTIVO);
            self::fail('La auditoría fallida debía interrumpir el descarte.');
        } catch (RuntimeException) {
            // Esperado.
        }

        self::assertSame(0, $vinculos->liberaciones);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
    }

    private function armar(
        InMemoryComprobanteRepository $repositorio,
        GuionArcaGateway $arca,
        InMemoryAuditTrail $auditoria,
        ?InMemoryComprobanteViajeRepository $vinculos = null,
        string $ahora = '2026-12-11 10:11:00',
    ): DescartarComprobantePendiente {
        return new DescartarComprobantePendiente(
            $repositorio,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable($ahora)),
            $arca,
            new AplicadorResultadoArca(),
            $auditoria,
            $vinculos,
        );
    }

    private function sembrarPendiente(InMemoryComprobanteRepository $repositorio, string $referencia, string $fecha): int
    {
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

    private function resultado(string $estado, ?string $codigo): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: $codigo,
            mensaje: 'Resultado del portal.',
            estado: $estado,
            referenciaExterna: 'ref-1',
        );
    }
}
