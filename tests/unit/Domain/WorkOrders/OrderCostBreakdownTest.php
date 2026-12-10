<?php

declare(strict_types=1);

use App\Domain\WorkOrders\OrderCostBreakdown;
use App\Domain\WorkOrders\OrderCostLine;
use PHPUnit\Framework\TestCase;

final class OrderCostBreakdownTest extends TestCase
{
    public function testSumaPorCategoriaYRespetaLaReglaDelTotal(): void
    {
        $totals = OrderCostBreakdown::totals([
            OrderCostLine::create(null, 'MANO_OBRA', 'Mano de obra', '1', '10000'),
            OrderCostLine::create(null, 'REPUESTO', 'Filtro', '2', '1500.50'),
            OrderCostLine::create(null, 'OTRO', 'Lavado', '1', '3000.38'),
        ]);

        self::assertSame('10000.00', $totals['costo_mano_obra']);
        self::assertSame('3001.00', $totals['costo_repuestos']);
        self::assertSame('3000.38', $totals['otros_costos']);
        self::assertSame('16001.38', $totals['costo_total']);
    }

    public function testSinLineasDevuelveTodoEnCero(): void
    {
        self::assertSame([
            'costo_mano_obra' => '0.00',
            'costo_repuestos' => '0.00',
            'otros_costos' => '0.00',
            'costo_total' => '0.00',
        ], OrderCostBreakdown::totals([]));
    }

    public function testRechazaUnTotalQueSuperaElMaximo(): void
    {
        $this->expectException(DomainException::class);

        $lines = [];
        for ($i = 0; $i < 12; $i++) {
            $lines[] = OrderCostLine::create(null, 'OTRO', 'Importe enorme', '9999.999', '9999999.9999');
        }

        OrderCostBreakdown::totals($lines);
    }
}
