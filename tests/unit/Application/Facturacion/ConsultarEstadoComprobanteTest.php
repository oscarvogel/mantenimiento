<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ConsultarEstadoComprobante;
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
use Tests\Support\Facturacion\GuionArcaGateway;
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryComprobanteViajeRepository;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class ConsultarEstadoComprobanteTest extends TestCase
{
    public function testUnPendienteSeActualizaCuandoElPortalLoAutoriza(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $comprobante = $this->comprobantePendiente();
        $id = $repositorio->createDraft($comprobante);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->autorizado());

        $caso = $this->caso($repositorio, $arca);
        $resultado = $caso->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertSame(42, $resultado->numero);
        self::assertSame('74123456789012', $resultado->cae);
        self::assertCount(1, $arca->statusCalls);

        $persistido = $repositorio->findForUpdate(7, $id);
        self::assertCount(2, $persistido?->historial() ?? []);
        self::assertSame(Comprobante::PENDIENTE, $persistido?->historial()[0]->estado());
        self::assertSame(Comprobante::AUTORIZADO, $persistido?->historial()[1]->estado());
    }

    public function testUnPendienteQueSiguePendienteNoAgregaHistorialNiGuarda(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente());
        $guardaInicial = $repositorio->saveCalls;

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendiente());

        $resultado = $this->caso($repositorio, $arca)->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame($guardaInicial, $repositorio->saveCalls);
        self::assertCount(1, $repositorio->findForUpdate(7, $id)?->historial() ?? []);
    }

    public function testUnAutorizadoNoSeVuelveAConsultar(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $comprobante = $this->comprobantePendiente();
        $comprobante->autorizar(42, '74123456789012', null, new DateTimeImmutable('2026-12-11 10:05:00'));
        $id = $repositorio->createDraft($comprobante);

        $arca = new GuionArcaGateway();
        $resultado = $this->caso($repositorio, $arca)->execute($this->actor(), $id);

        self::assertSame(Comprobante::AUTORIZADO, $resultado->estado);
        self::assertCount(0, $arca->statusCalls);
    }

    public function testNoConsultaUnComprobanteDeOtraEmpresa(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente(8));

        $arca = new GuionArcaGateway();
        $caso = $this->caso($repositorio, $arca);

        try {
            $caso->execute($this->actor(7), $id);
            self::fail('Un comprobante de otra empresa no se consulta.');
        } catch (DomainException) {
            self::assertCount(0, $arca->statusCalls);
        }
    }

    public function testUnRechazoDefinitivoLiberaLosTramosDelViaje(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente());

        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->rechazado());

        $resultado = $this->caso($repositorio, $arca, $vinculos)->execute($this->actor(), $id);

        self::assertSame(Comprobante::RECHAZADO, $resultado->estado);
        self::assertSame(1, $vinculos->liberaciones);
        self::assertSame([], $vinculos->links());
    }

    public function testUnPendienteQueSiguePendienteConservaElVinculo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente());

        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendiente());

        $this->caso($repositorio, $arca, $vinculos)->execute($this->actor(), $id);

        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
    }

    public function testEmisionInciertaConNumeroSiguePendienteYNoLiberaElVinculo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente());

        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->incierta());

        $resultado = $this->caso($repositorio, $arca, $vinculos)->execute($this->actor(), $id);

        self::assertSame(Comprobante::PENDIENTE, $resultado->estado);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_INCIERTA, $resultado->codigo);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
        self::assertSame([], $arca->authorizeCalls);
        self::assertSame(AutorizacionResult::CODIGO_EMISION_INCIERTA, $repositorio->findForUpdate(7, $id)?->ultimoEstado()?->codigo());
    }

    public function testUnAutorizadoConservaElVinculo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente());

        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->autorizado());

        $this->caso($repositorio, $arca, $vinculos)->execute($this->actor(), $id);

        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
    }

    private function caso(
        InMemoryComprobanteRepository $repositorio,
        GuionArcaGateway $arca,
        ?InMemoryComprobanteViajeRepository $vinculos = null,
    ): ConsultarEstadoComprobante {
        return new ConsultarEstadoComprobante(
            $repositorio,
            new InmediataFacturacionUnitOfWork(),
            new RelojFacturacionFijo(new DateTimeImmutable('2026-12-11 10:00:00')),
            $arca,
            new AplicadorResultadoArca(),
            $vinculos,
        );
    }

    private function actor(int $companyId = 7): ActorContext
    {
        return new ActorContext(1, $companyId, false, true, ['Administrador'], ['facturacion.emitir'], []);
    }

    private function comprobantePendiente(int $companyId = 7): Comprobante
    {
        $renglon = new DetalleComprobante(
            1,
            'Servicio de mantenimiento',
            Cantidad::desdeString('1.0000'),
            PrecioUnitario::desdeString('100.0000'),
            new AlicuotaIva(5, '21.000'),
        );

        $comprobante = Comprobante::crearBorrador(
            $companyId,
            5,
            6,
            1,
            ReferenciaExterna::desde('ref-1'),
            new DateTimeImmutable('2026-12-11'),
            1,
            [$renglon],
        );

        $comprobante->marcarPendiente(null, 'Estado incierto', new DateTimeImmutable('2026-12-11 10:00:00'));

        return $comprobante;
    }

    private function autorizado(): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: true,
            cae: '74123456789012',
            caeVencimiento: new DateTimeImmutable('2027-01-01'),
            estado: AutorizacionResult::ESTADO_AUTORIZADO,
            numero: 42,
            referenciaExterna: 'ref-1',
        );
    }

    private function pendiente(): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            mensaje: 'El portal todavía está procesando el comprobante.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: 'ref-1',
        );
    }

    private function incierta(): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: AutorizacionResult::CODIGO_EMISION_INCIERTA,
            mensaje: 'El portal informó un error con un número reservado.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: 'ref-1',
        );
    }

    private function rechazado(): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            codigo: '10016',
            mensaje: 'El comprobante no cumple con los requisitos.',
            estado: AutorizacionResult::ESTADO_RECHAZADO,
            referenciaExterna: 'ref-1',
        );
    }
}
