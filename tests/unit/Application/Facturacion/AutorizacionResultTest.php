<?php

declare(strict_types=1);

use App\Application\Facturacion\AutorizacionResult;
use PHPUnit\Framework\TestCase;

/**
 * El resultado distingue autorizado, rechazado, pendiente y error.
 * Rechazado, pendiente y error son resultados, nunca excepciones.
 */
final class AutorizacionResultTest extends TestCase
{
    public function testAutorizadoDerivaElEstado(): void
    {
        $result = new AutorizacionResult(
            true,
            '70400000000001',
            new DateTimeImmutable('2026-12-20'),
            numero: 42,
            referenciaExterna: 'ref-1',
        );

        self::assertTrue($result->aprobado);
        self::assertSame(AutorizacionResult::ESTADO_AUTORIZADO, $result->estado);
        self::assertSame(42, $result->numero);
        self::assertSame('ref-1', $result->referenciaExterna);
        self::assertFalse($result->rechazado());
        self::assertFalse($result->pendiente());
        self::assertSame([], $result->observaciones);
    }

    public function testRechazadoPorDefectoNoEsPendiente(): void
    {
        $result = new AutorizacionResult(false, codigo: '10016', mensaje: 'Rechazado de prueba');

        self::assertFalse($result->aprobado);
        self::assertSame(AutorizacionResult::ESTADO_RECHAZADO, $result->estado);
        self::assertTrue($result->rechazado());
        self::assertFalse($result->pendiente());
        self::assertNull($result->numero);
    }

    public function testPendienteEsUnTercerEstadoNiAprobadoNiRechazado(): void
    {
        $result = new AutorizacionResult(
            false,
            mensaje: 'El portal no tiene un comprobante con esa referencia.',
            estado: AutorizacionResult::ESTADO_PENDIENTE,
            referenciaExterna: 'ref-pendiente',
            observaciones: ['Reintentar la consulta, no la emision.'],
        );

        self::assertTrue($result->pendiente());
        self::assertFalse($result->rechazado());
        self::assertFalse($result->aprobado);
        self::assertSame(['Reintentar la consulta, no la emision.'], $result->observaciones);
    }

    public function testErrorEsUnResultadoSinCaeNiAprobacion(): void
    {
        $result = new AutorizacionResult(
            false,
            codigo: 'AFIP_NO_DISPONIBLE',
            mensaje: 'ARCA no respondio al portal.',
            estado: AutorizacionResult::ESTADO_ERROR,
            referenciaExterna: 'ref-error',
        );

        self::assertTrue($result->error());
        self::assertFalse($result->rechazado(), 'ERROR no es un rechazo de ARCA: no hubo emision.');
        self::assertFalse($result->pendiente());
        self::assertFalse($result->aprobado);
        self::assertSame(AutorizacionResult::ESTADO_ERROR, $result->estado);
        self::assertNull($result->cae);
        self::assertNull($result->numero);
    }

    public function testErrorConAprobadoSeRechaza(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AutorizacionResult(true, estado: AutorizacionResult::ESTADO_ERROR);
    }

    public function testEstadoInvalidoOContradictorioSeRechaza(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AutorizacionResult(true, estado: 'OTRO');
    }

    public function testAprobadoContradiciendoElEstadoSeRechaza(): void
    {
        try {
            new AutorizacionResult(true, estado: AutorizacionResult::ESTADO_PENDIENTE);
            self::fail('Aprobado con estado pendiente es una contradiccion.');
        } catch (InvalidArgumentException) {
            self::assertSame(AutorizacionResult::ESTADO_AUTORIZADO, AutorizacionResult::ESTADO_AUTORIZADO);
        }

        $this->expectException(InvalidArgumentException::class);

        new AutorizacionResult(false, estado: AutorizacionResult::ESTADO_AUTORIZADO);
    }
}
