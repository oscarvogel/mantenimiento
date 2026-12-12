<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Trips;

use App\Application\Trips\EstadoFacturacionDeViajeResumen;
use PHPUnit\Framework\TestCase;

final class EstadoFacturacionDeViajeResumenTest extends TestCase
{
    public function testUnViajeSinTramosNoEsFacturable(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::NO_FACTURABLE,
            EstadoFacturacionDeViajeResumen::porTramos(false, []),
        );
    }

    public function testUnViajeCanceladoNoEsFacturableAunqueSusTramosEstuvieranListos(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::NO_FACTURABLE,
            EstadoFacturacionDeViajeResumen::porTramos(true, [
                ['facturable' => true, 'estado' => null],
            ]),
        );
    }

    public function testTramosFacturablesSinVincularQuedanSinFacturar(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::SIN_FACTURAR,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => true, 'estado' => null],
                ['facturable' => true, 'estado' => null],
            ]),
        );
    }

    public function testTramosBloqueadosSinFacturablesNoSonFacturables(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::NO_FACTURABLE,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => false, 'estado' => null],
            ]),
        );
    }

    public function testTodosAutorizadosEsFacturado(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::FACTURADO,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => false, 'estado' => 'AUTORIZADO'],
                ['facturable' => false, 'estado' => 'AUTORIZADO'],
            ]),
        );
    }

    public function testPendientesSinAutorizadosEsEnProceso(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::EN_PROCESO,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => false, 'estado' => 'PENDIENTE'],
                ['facturable' => true, 'estado' => null],
            ]),
        );
    }

    public function testUnaMezclaDeAutorizadosYPendientesEsParcial(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::PARCIAL,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => false, 'estado' => 'AUTORIZADO'],
                ['facturable' => false, 'estado' => 'PENDIENTE'],
            ]),
        );
    }

    public function testUnTramoAutorizadoConOtroFacturableEsParcial(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::PARCIAL,
            EstadoFacturacionDeViajeResumen::porTramos(false, [
                ['facturable' => false, 'estado' => 'AUTORIZADO'],
                ['facturable' => true, 'estado' => null],
            ]),
        );
    }

    public function testElListadoInfoSinFacturarCuandoNoHayVinculos(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::SIN_FACTURAR,
            EstadoFacturacionDeViajeResumen::porConteos(false, 2, 0, 0),
        );
    }

    public function testElListadoConTodosAutorizadosEsFacturado(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::FACTURADO,
            EstadoFacturacionDeViajeResumen::porConteos(false, 2, 2, 0),
        );
    }

    public function testElListadoConPendientesEsEnProceso(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::EN_PROCESO,
            EstadoFacturacionDeViajeResumen::porConteos(false, 3, 0, 2),
        );
    }

    public function testElListadoConMezclaEsParcial(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::PARCIAL,
            EstadoFacturacionDeViajeResumen::porConteos(false, 3, 1, 1),
        );
    }

    public function testElListadoDeUnViajeCanceladoNoEsFacturable(): void
    {
        self::assertSame(
            EstadoFacturacionDeViajeResumen::NO_FACTURABLE,
            EstadoFacturacionDeViajeResumen::porConteos(true, 2, 0, 0),
        );
    }

    public function testLasEtiquetasSonHumanas(): void
    {
        self::assertSame('Facturado', EstadoFacturacionDeViajeResumen::label('facturado'));
        self::assertSame('En proceso', EstadoFacturacionDeViajeResumen::label('en_proceso'));
        self::assertSame('Sin facturar', EstadoFacturacionDeViajeResumen::label('sin_facturar'));
    }
}
