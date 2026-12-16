<?php

declare(strict_types=1);

use App\Domain\Measurement\OdometroSinMillon;
use PHPUnit\Framework\TestCase;

final class OdometroSinMillonTest extends TestCase
{
    public function testReconstruyeLecturaDeSeisDigitosEnEquipoQuePasoElMillon(): void
    {
        self::assertSame(1_018_188, (new OdometroSinMillon(18188, 1_015_000))->reconstruido());
    }

    public function testNoReconstruyeCuandoElValorVisibleNoEsMenorAlActual(): void
    {
        self::assertNull((new OdometroSinMillon(18188, 1_018_188))->reconstruido());
    }

    public function testReconstruyeAlCruzarDeUnMillonAlSiguiente(): void
    {
        self::assertSame(2_002_100, (new OdometroSinMillon(2100, 1_999_000))->reconstruido());
    }

    public function testNoReconstruyeEquiposConMenosDeUnMillon(): void
    {
        self::assertNull((new OdometroSinMillon(18188, 999_000))->reconstruido());
    }

    public function testNoReconstruyeFueraDeLaTolerancia(): void
    {
        self::assertNull((new OdometroSinMillon(18188, 1_030_000))->reconstruido());
    }

    public function testNoReconstruyeConValoresNulos(): void
    {
        self::assertNull((new OdometroSinMillon(null, 1_015_000))->reconstruido());
        self::assertNull((new OdometroSinMillon(18188, null))->reconstruido());
        self::assertNull((new OdometroSinMillon(null, null))->reconstruido());
    }

    public function testNoReconstruyeCuandoLaLecturaYaTraeMillon(): void
    {
        self::assertNull((new OdometroSinMillon(1_200_000, 1_100_000))->reconstruido());
    }

    public function testToleranciaIncluyeElLimiteYRechazaUnKilometroMas(): void
    {
        self::assertSame(1_010_000, (new OdometroSinMillon(10000, 1_005_000))->reconstruido());
        self::assertNull((new OdometroSinMillon(10001, 1_005_000))->reconstruido());
    }

    public function testConstantesDeDominio(): void
    {
        self::assertSame(1_000_000, OdometroSinMillon::MODULO);
        self::assertSame(5000, OdometroSinMillon::TOLERANCIA_KM);
    }
}
