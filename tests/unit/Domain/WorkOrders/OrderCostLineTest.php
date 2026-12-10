<?php

declare(strict_types=1);

use App\Domain\WorkOrders\OrderCostLine;
use PHPUnit\Framework\TestCase;

final class OrderCostLineTest extends TestCase
{
    public function testCalculaElImporteConAritmeticaEntera(): void
    {
        $line = OrderCostLine::create(7, 'REPUESTO', 'Filtro de aceite', '2', '1500.50', '1500.5000');

        self::assertSame('2.000', $line->quantity);
        self::assertSame('1500.5000', $line->unitPrice);
        self::assertSame('3001.00', $line->amount);
        self::assertSame(OrderCostLine::ORIGEN_LISTA, $line->priceOrigin);
    }

    public function testRedondeaUnaSolaVezAlCentavo(): void
    {
        // 3 × 0,3333 = 0,9999 => 1,00 y no 0,99 por redondear la cantidad antes.
        $line = OrderCostLine::create(null, 'OTRO', 'Insumo', '3', '0.3333');

        self::assertSame('1.00', $line->amount);
        self::assertSame(OrderCostLine::ORIGEN_INFORMADO, $line->priceOrigin);
    }

    public function testDistinguePrecioDeListaDeImporteAjustado(): void
    {
        $ajustado = OrderCostLine::create(7, 'MANO_OBRA', 'Mano de obra service', '1', '12000', '10000.0000');

        self::assertSame(OrderCostLine::ORIGEN_AJUSTADO, $ajustado->priceOrigin);
        self::assertSame('12000.00', $ajustado->amount);
    }

    public function testAceptaComaDecimal(): void
    {
        $line = OrderCostLine::create(null, 'OTRO', 'Lavado', '1,5', '2000,25');

        self::assertSame('1.500', $line->quantity);
        self::assertSame('2000.2500', $line->unitPrice);
        self::assertSame('3000.38', $line->amount);
    }

    public function testRechazaCategoriaInvalida(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('categoría');

        OrderCostLine::create(null, 'INSUMOS', 'Filtro', '1', '10');
    }

    public function testRechazaNombreVacio(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('nombre');

        OrderCostLine::create(null, 'OTRO', '   ', '1', '10');
    }

    public function testRechazaCantidadCero(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cantidad');

        OrderCostLine::create(null, 'OTRO', 'Lavado', '0', '10');
    }

    public function testRechazaCantidadConMasDeTresDecimales(): void
    {
        $this->expectException(DomainException::class);

        OrderCostLine::create(null, 'OTRO', 'Lavado', '1.2345', '10');
    }

    public function testRechazaImporteNegativo(): void
    {
        $this->expectException(DomainException::class);

        OrderCostLine::create(null, 'OTRO', 'Lavado', '1', '-10');
    }

    public function testRechazaImporteConMasDeCuatroDecimales(): void
    {
        $this->expectException(DomainException::class);

        OrderCostLine::create(null, 'OTRO', 'Lavado', '1', '10.12345');
    }

    public function testRechazaImporteUnitarioAbsurdo(): void
    {
        $this->expectException(DomainException::class);

        OrderCostLine::create(null, 'OTRO', 'Lavado', '1', '99999999999999');
    }

    public function testExponeLaFilaDelSnapshot(): void
    {
        $line = OrderCostLine::create(4, 'MANO_OBRA', 'Mano de obra', '1', '10000', '10000.0000');

        self::assertSame([
            'concepto_id' => 4,
            'categoria' => 'MANO_OBRA',
            'nombre' => 'Mano de obra',
            'cantidad' => '1.000',
            'importe_unitario' => '10000.0000',
            'importe' => '10000.00',
            'origen_precio' => 'LISTA',
        ], $line->toRow());
    }
}
