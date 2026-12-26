<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Facturacion;

use App\Application\Facturacion\AplicadorResultadoArca;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ConsultarEstadoComprobante;
use App\Application\Facturacion\ReconciliarComprobantesPendientes;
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
use Tests\Support\Facturacion\InMemoryComprobanteRepository;
use Tests\Support\Facturacion\InMemoryComprobanteViajeRepository;
use Tests\Support\Facturacion\InmediataFacturacionUnitOfWork;
use Tests\Support\Facturacion\RelojFacturacionFijo;

final class ReconciliarComprobantesPendientesTest extends TestCase
{
    private const AHORA = '2026-12-11 10:00:00';

    public function testSoloConsultaPendientesAnterioresAlCorte(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $repositorio->createDraft($this->comprobantePendiente(7, 'ref-joven', 5));
        $repositorio->createDraft($this->comprobantePendiente(7, 'ref-viejo', 15));

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendiente());

        $resultado = $this->caso($repositorio, $arca)->execute(10);

        self::assertSame(1, $resultado['revisados']);
        self::assertSame(1, $resultado['pendientes']);
        self::assertCount(1, $arca->statusCalls);
        self::assertSame([7, 'ref-viejo'], $arca->statusCalls[0]);
        self::assertSame('2026-12-11 09:50:00', $resultado['corte']);
    }

    public function testUnPendienteQueSiguePendienteNoGuardaNiLiberaElVinculo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-pendiente', 15));
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendiente());

        $resultado = $this->caso($repositorio, $arca, $vinculos)->execute();

        self::assertSame(0, $repositorio->saveCalls);
        self::assertCount(1, $repositorio->findForUpdate(7, $id)?->historial() ?? []);
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
        self::assertSame(1, $resultado['pendientes']);
        self::assertSame([], $arca->authorizeCalls);
    }

    public function testErrorConNumeroEnElBarridoSiguePendienteYNoRepiteNovedadesNiLlamaAuthorize(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-incierta', 15));
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->incierta());
        $arca->encolarConsulta($this->incierta());
        $caso = $this->caso($repositorio, $arca, $vinculos);

        $caso->execute();
        $guardados = $repositorio->saveCalls;
        $historial = count($repositorio->findForUpdate(7, $id)?->historial() ?? []);

        $caso->execute();

        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $id)?->estado());
        self::assertSame($guardados, $repositorio->saveCalls, 'El barrido repetido no agrega novedades iguales.');
        self::assertSame($historial, count($repositorio->findForUpdate(7, $id)?->historial() ?? []));
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
        self::assertSame([], $arca->authorizeCalls);
    }

    public function testUnPendienteAutorizadoPasaAAutorizadoYConservaElVinculo(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-autorizada', 15));
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->autorizado());

        $resultado = $this->caso($repositorio, $arca, $vinculos)->execute();

        self::assertSame(Comprobante::AUTORIZADO, $repositorio->findForUpdate(7, $id)?->estado());
        self::assertSame(1, $repositorio->saveCalls);
        self::assertSame(0, $vinculos->liberaciones);
        self::assertCount(1, $vinculos->links());
        self::assertSame(1, $resultado['autorizados']);
        self::assertSame([], $arca->authorizeCalls);
    }

    public function testUnPendienteRechazadoQuedaRechazadoYLiberaTramos(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $id = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-rechazada', 15));
        $vinculos = new InMemoryComprobanteViajeRepository();
        $vinculos->sembrar(7, $id, 11);

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->rechazado());

        $resultado = $this->caso($repositorio, $arca, $vinculos)->execute();

        self::assertSame(Comprobante::RECHAZADO, $repositorio->findForUpdate(7, $id)?->estado());
        self::assertSame(1, $vinculos->liberaciones);
        self::assertSame([], $vinculos->links());
        self::assertSame(1, $resultado['rechazados']);
        self::assertSame([], $arca->authorizeCalls);
    }

    public function testMultiempresaYFiltroPorEmpresa(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $repositorio->createDraft($this->comprobantePendiente(8, 'ref-empresa-8', 15));
        $repositorio->createDraft($this->comprobantePendiente(7, 'ref-empresa-7', 15));

        $arca = new GuionArcaGateway();
        $arca->encolarConsulta($this->pendiente());
        $arca->encolarConsulta($this->autorizado());

        $resultado = $this->caso($repositorio, $arca)->execute();

        self::assertSame(2, $resultado['revisados']);
        self::assertSame(1, $resultado['pendientes']);
        self::assertSame(1, $resultado['autorizados']);
        self::assertSame([7, 8], array_column($resultado['empresas'], 'empresa_id'));
        self::assertSame(['ref-empresa-7', 'ref-empresa-8'], array_column($arca->statusCalls, 1));

        $repositorioFiltrado = new InMemoryComprobanteRepository();
        $repositorioFiltrado->createDraft($this->comprobantePendiente(8, 'ref-empresa-8', 15));
        $idSiete = $repositorioFiltrado->createDraft($this->comprobantePendiente(7, 'ref-empresa-7', 15));

        $arcaFiltrado = new GuionArcaGateway();
        $arcaFiltrado->encolarConsulta($this->pendiente());
        $respuesta = $this->caso($repositorioFiltrado, $arcaFiltrado)->execute(10, 7);

        self::assertSame(7, $respuesta['empresa_id']);
        self::assertCount(1, $respuesta['empresas']);
        self::assertSame(7, $respuesta['empresas'][0]['empresa_id']);
        self::assertSame(1, $respuesta['revisados']);
        self::assertSame([[7, 'ref-empresa-7']], $arcaFiltrado->statusCalls);
        self::assertSame(Comprobante::PENDIENTE, $repositorioFiltrado->findForUpdate(7, $idSiete)?->estado());
        self::assertSame(Comprobante::PENDIENTE, $repositorioFiltrado->findByExternalReference(8, 'ref-empresa-8')?->estado());
    }

    public function testLaFallaDeUnCandidatoNoAbortaElRestoYQuedaEnDetallesFalla(): void
    {
        $repositorio = new InMemoryComprobanteRepository();
        $idUno = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-falla', 15));
        $idDos = $repositorio->createDraft($this->comprobantePendiente(7, 'ref-ok', 15));

        $arca = new GuionArcaGateway();
        $mensajeLargo = str_repeat('x', 250);
        $arca->encolarConsulta(new RuntimeException($mensajeLargo));
        $arca->encolarConsulta($this->autorizado());

        $resultado = $this->caso($repositorio, $arca)->execute();

        self::assertSame(2, $resultado['revisados']);
        self::assertSame(1, $resultado['fallas']);
        self::assertSame(1, $resultado['autorizados']);
        self::assertCount(1, $resultado['detalles_falla']);
        self::assertSame([
            'empresa_id' => 7,
            'comprobante_id' => $idUno,
            'tipo' => RuntimeException::class,
            'mensaje' => mb_substr($mensajeLargo, 0, 200),
        ], $resultado['detalles_falla'][0]);
        self::assertSame(200, mb_strlen($resultado['detalles_falla'][0]['mensaje']));
        self::assertSame(Comprobante::PENDIENTE, $repositorio->findForUpdate(7, $idUno)?->estado());
        self::assertSame(Comprobante::AUTORIZADO, $repositorio->findForUpdate(7, $idDos)?->estado());
        self::assertSame(1, $resultado['empresas'][0]['fallas']);
        self::assertSame([], $arca->authorizeCalls);
    }

    public function testMinutosMenoresAUnoSonRechazados(): void
    {
        $repositorio = new InMemoryComprobanteRepository();

        $this->expectException(DomainException::class);
        $this->caso($repositorio, new GuionArcaGateway())->execute(0);
    }

    public function testEmpresaNoPositivaEsRechazada(): void
    {
        $repositorio = new InMemoryComprobanteRepository();

        $this->expectException(DomainException::class);
        $this->caso($repositorio, new GuionArcaGateway())->execute(10, 0);
    }

    private function caso(
        InMemoryComprobanteRepository $repositorio,
        GuionArcaGateway $arca,
        ?InMemoryComprobanteViajeRepository $vinculos = null,
    ): ReconciliarComprobantesPendientes {
        $reloj = $this->reloj();
        $consultar = new ConsultarEstadoComprobante(
            $repositorio,
            new InmediataFacturacionUnitOfWork(),
            $reloj,
            $arca,
            new AplicadorResultadoArca(),
            $vinculos,
        );

        return new ReconciliarComprobantesPendientes($repositorio, $consultar, $reloj);
    }

    private function reloj(): RelojFacturacionFijo
    {
        return new RelojFacturacionFijo(new DateTimeImmutable(self::AHORA));
    }

    private function comprobantePendiente(int $companyId, string $referencia, int $antiguedadMinutos): Comprobante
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
            ReferenciaExterna::desde($referencia),
            new DateTimeImmutable('2026-12-11'),
            1,
            [$renglon],
        );

        $comprobante->marcarPendiente(
            null,
            'Estado incierto',
            (new DateTimeImmutable(self::AHORA))->modify('-' . $antiguedadMinutos . ' minutes'),
        );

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

    private function pendiente(): AutorizacionResult
    {
        return new AutorizacionResult(
            aprobado: false,
            mensaje: 'El portal todavía está procesando el comprobante.',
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
