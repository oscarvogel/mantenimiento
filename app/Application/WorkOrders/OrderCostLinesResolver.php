<?php

declare(strict_types=1);

namespace App\Application\WorkOrders;

use App\Application\WorkOrders\Port\CostConceptCatalog;
use App\Domain\WorkOrders\OrderCostLine;
use DomainException;

/**
 * Traduce las filas de costo que llegan del cierre en líneas de dominio.
 *
 * El nombre y la categoría de un concepto salen siempre del catálogo: el formulario solo
 * elige el concepto, la cantidad y —si el concepto lo permite— el importe unitario. Un
 * concepto que no existe en la empresa, que está inactivo o que no admite cambio de
 * importe se rechaza acá y no llega a la orden.
 */
final class OrderCostLinesResolver
{
    public function __construct(private readonly CostConceptCatalog $catalog)
    {
    }

    /**
     * @param list<array<string,mixed>> $rows
     *
     * @return list<OrderCostLine>
     */
    public function resolve(int $companyId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $conceptIds = [];
        foreach ($rows as $row) {
            $conceptId = $this->positiveId($row['concepto_id'] ?? null);
            if ($conceptId !== null) {
                $conceptIds[$conceptId] = $conceptId;
            }
        }

        $concepts = $this->catalog->findMany($companyId, array_values($conceptIds));

        $lines = [];
        foreach ($rows as $row) {
            $conceptId = $this->positiveId($row['concepto_id'] ?? null);
            $quantity = $row['cantidad'] ?? null;
            $unitPrice = $row['importe_unitario'] ?? null;

            if ($conceptId === null) {
                $lines[] = OrderCostLine::create(
                    null,
                    (string) ($row['categoria'] ?? ''),
                    (string) ($row['nombre'] ?? ''),
                    $quantity,
                    $unitPrice,
                );
                continue;
            }

            $concept = $concepts[$conceptId] ?? null;
            if ($concept === null) {
                throw new DomainException('Uno de los conceptos de costo seleccionados no existe en la empresa.');
            }
            if (! $concept['activo']) {
                throw new DomainException('El concepto «' . $concept['nombre'] . '» está inactivo: quitalo del cierre o reactivá el concepto.');
            }

            $line = OrderCostLine::create(
                $conceptId,
                $concept['categoria'],
                $concept['nombre'],
                $quantity,
                $unitPrice,
                $concept['importe_unitario'],
            );

            if (! $concept['permite_editar_importe'] && $line->priceOrigin !== OrderCostLine::ORIGEN_LISTA) {
                throw new DomainException('El concepto «' . $concept['nombre'] . '» no permite modificar su importe unitario.');
            }

            $lines[] = $line;
        }

        return $lines;
    }

    private function positiveId(mixed $value): ?int
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value <= 0) {
            throw new DomainException('El concepto de costo indicado no es válido.');
        }

        return (int) $value;
    }
}
