<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Facturacion;

use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\CalculoDeNetos;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\PrecioUnitario;
use DomainException;
use PHPUnit\Framework\TestCase;

final class CalculoDeNetosTest extends TestCase
{
    public function testAcumulaDecimalesYRedondeaUnaSolaVezAlResultado(): void
    {
        // Cada renglón vale 10.0050: a dos decimales serían 10.01 y la suma
        // daría 30.03. El cálculo correcto acumula a cuatro decimales
        // (30.0150) y redondea una sola vez a 30.02.
        $renglones = [
            $this->renglon(1, '1.0000', '10.0050'),
            $this->renglon(2, '1.0000', '10.0050'),
            $this->renglon(3, '1.0000', '10.0050'),
        ];

        $resultado = (new CalculoDeNetos())->calcular($renglones);

        self::assertSame('30.02', $resultado->impNeto->valor());
        self::assertSame('6.30', $resultado->impIva->valor());
        self::assertSame('36.32', $resultado->impTotal->valor());
        self::assertCount(1, $resultado->alicuotas);
        self::assertSame('30.02', $resultado->alicuotas[0]->baseImponible->valor());
        self::assertSame('6.30', $resultado->alicuotas[0]->importe->valor());
    }

    public function testSeparaElIvaPorAlicuota(): void
    {
        $renglones = [
            $this->renglon(1, '1.0000', '100.0000', 5, '21.000'),
            $this->renglon(2, '1.0000', '50.0000', 4, '10.500'),
        ];

        $resultado = (new CalculoDeNetos())->calcular($renglones);

        self::assertSame('150.00', $resultado->impNeto->valor());
        self::assertSame('26.25', $resultado->impIva->valor());
        self::assertSame('176.25', $resultado->impTotal->valor());
        self::assertCount(2, $resultado->alicuotas);
        self::assertSame(5, $resultado->alicuotas[0]->alicuotaIvaId);
        self::assertSame('100.00', $resultado->alicuotas[0]->baseImponible->valor());
        self::assertSame('21.00', $resultado->alicuotas[0]->importe->valor());
        self::assertSame(4, $resultado->alicuotas[1]->alicuotaIvaId);
        self::assertSame('50.00', $resultado->alicuotas[1]->baseImponible->valor());
        self::assertSame('5.25', $resultado->alicuotas[1]->importe->valor());
    }

    public function testUnaAlicuotaCeroNoGeneraIva(): void
    {
        $renglones = [$this->renglon(1, '1.0000', '100.0000', 3, '0.000')];

        $resultado = (new CalculoDeNetos())->calcular($renglones);

        self::assertSame('100.00', $resultado->impNeto->valor());
        self::assertSame('0.00', $resultado->impIva->valor());
        self::assertSame('100.00', $resultado->impTotal->valor());
        self::assertSame('0.00', $resultado->alicuotas[0]->importe->valor());
    }

    public function testRechazaUnCalculoSinRenglones(): void
    {
        $this->expectException(DomainException::class);

        (new CalculoDeNetos())->calcular([]);
    }

    public function testRechazaLaMismaAlicuotaConPorcentajesDistintos(): void
    {
        $this->expectException(DomainException::class);

        (new CalculoDeNetos())->calcular([
            $this->renglon(1, '1.0000', '100.0000', 5, '21.000'),
            $this->renglon(2, '1.0000', '100.0000', 5, '10.500'),
        ]);
    }

    public function testConservaElCodigoDeArcaDeLaAlicuota(): void
    {
        $resultado = (new CalculoDeNetos())->calcular([
            $this->renglon(1, '1.0000', '100.0000', 9, '21.000', 5),
        ]);

        self::assertSame(9, $resultado->alicuotas[0]->alicuotaIvaId);
        self::assertSame(5, $resultado->alicuotas[0]->codigoArca);
    }

    public function testRechazaLaMismaAlicuotaConCodigosDeArcaDistintos(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('códigos de ARCA distintos');

        (new CalculoDeNetos())->calcular([
            $this->renglon(1, '1.0000', '100.0000', 9, '21.000', 5),
            $this->renglon(2, '1.0000', '100.0000', 9, '21.000', 4),
        ]);
    }

    public function testElCalculoEnVivoDelFormularioCoincideConElPersistido(): void
    {
        // Mismo caso que `frontend/src/pages/facturacion/netos.test.js`: la
        // vista previa usa la regla del dominio y el total persistido coincide.
        $renglones = [
            $this->renglon(1, '2.0000', '100.0000', 5, '21.000'),
            $this->renglon(2, '1.5000', '33.3333', 4, '10.500'),
        ];

        $resultado = (new CalculoDeNetos())->calcular($renglones);

        self::assertSame('250.00', $resultado->impNeto->valor());
        self::assertSame('47.25', $resultado->impIva->valor());
        self::assertSame('297.25', $resultado->impTotal->valor());
    }

    private function renglon(
        int $secuencia,
        string $cantidad,
        string $precio,
        int $alicuotaId = 5,
        string $porcentaje = '21.000',
        ?int $codigoArca = null,
    ): DetalleComprobante {
        return new DetalleComprobante(
            $secuencia,
            'Servicio ' . $secuencia,
            Cantidad::desdeString($cantidad),
            PrecioUnitario::desdeString($precio),
            new AlicuotaIva($alicuotaId, $porcentaje, $codigoArca),
        );
    }
}
