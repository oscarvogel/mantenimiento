<?php

declare(strict_types=1);

namespace App\Domain\WorkOrders;

use DomainException;

/**
 * Desglose del costo de una orden a partir de sus líneas.
 *
 * Mantiene la regla de la especificación §5.8: el costo total es mano de obra más
 * repuestos más otros costos. Acá se calcula una sola vez, en enteros, y el resultado
 * es el que se escribe en `ordenes_trabajo`.
 */
final class OrderCostBreakdown
{
    public const MAX_TOTAL_CENTAVOS = OrderCostLine::MAX_IMPORTE_CENTAVOS;

    /**
     * @param list<OrderCostLine> $lines
     *
     * @return array{costo_mano_obra:string,costo_repuestos:string,otros_costos:string,costo_total:string}
     */
    public static function totals(array $lines): array
    {
        $byCategory = [
            OrderCostLine::CATEGORIA_MANO_OBRA => 0,
            OrderCostLine::CATEGORIA_REPUESTOS => 0,
            OrderCostLine::CATEGORIA_OTROS => 0,
        ];

        foreach ($lines as $line) {
            $byCategory[$line->category] += $line->amountCents();
        }

        $total = $byCategory[OrderCostLine::CATEGORIA_MANO_OBRA]
            + $byCategory[OrderCostLine::CATEGORIA_REPUESTOS]
            + $byCategory[OrderCostLine::CATEGORIA_OTROS];

        if ($total > self::MAX_TOTAL_CENTAVOS) {
            throw new DomainException('El costo total de la orden supera el importe máximo permitido.');
        }

        return [
            'costo_mano_obra' => self::money($byCategory[OrderCostLine::CATEGORIA_MANO_OBRA]),
            'costo_repuestos' => self::money($byCategory[OrderCostLine::CATEGORIA_REPUESTOS]),
            'otros_costos' => self::money($byCategory[OrderCostLine::CATEGORIA_OTROS]),
            'costo_total' => self::money($total),
        ];
    }

    private static function money(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
