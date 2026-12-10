<?php

declare(strict_types=1);

namespace App\Presentation;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\CostConcepts\ListCostConcepts;
use App\Infrastructure\WorkOrders\CodeIgniterCostConceptCatalog;

/**
 * Contexto de conceptos de costo para las pantallas que cierran órdenes.
 *
 * Sin `costos_conceptos.ver` devuelve el contexto apagado y las pantallas siguen mostrando
 * los tres importes de siempre. Con el permiso, cada orden llega con los conceptos de su
 * tipo de servicio precargados y con el catálogo activo para agregar otros.
 */
final class OrderCostContext
{
    /**
     * @param list<array<string,mixed>> $orders Filas de `ordenes_trabajo` con `id` y `tipo_servicio_id`.
     *
     * @return array{enabled:bool,concepts:list<array<string,mixed>>,templates:array<int,list<array<string,mixed>>>}
     */
    public function forOrders(ActorContext $actor, array $orders): array
    {
        if (! $actor->hasPermission('costos_conceptos.ver') || $actor->companyId() === null) {
            return ['enabled' => false, 'concepts' => [], 'templates' => []];
        }

        $catalog = new CodeIgniterCostConceptCatalog(db_connect());
        $concepts = (new ListCostConcepts($catalog))->execute($actor, true);

        $templatesByService = [];
        $templates = [];
        foreach ($orders as $order) {
            $orderId = (int) ($order['id'] ?? 0);
            $serviceTypeId = (int) ($order['tipo_servicio_id'] ?? 0);
            if ($orderId <= 0 || $serviceTypeId <= 0) {
                continue;
            }

            $templatesByService[$serviceTypeId] ??= $catalog->template((int) $actor->companyId(), $serviceTypeId);
            $templates[$orderId] = array_map([$this, 'templateLine'], $templatesByService[$serviceTypeId]);
        }

        return [
            'enabled' => true,
            'concepts' => array_map([$this, 'concept'], $concepts),
            'templates' => $templates,
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function concept(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['nombre'],
            'category' => (string) $row['categoria'],
            'unit' => (string) $row['unidad'],
            'unitPrice' => (string) $row['importe_unitario'],
            'editable' => (bool) $row['permite_editar_importe'],
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function templateLine(array $row): array
    {
        return [
            'conceptId' => (int) $row['concepto_id'],
            'name' => (string) $row['nombre'],
            'category' => (string) $row['categoria'],
            'unit' => (string) $row['unidad'],
            'unitPrice' => (string) $row['importe_unitario'],
            'quantity' => (string) $row['cantidad'],
            'editable' => (bool) $row['permite_editar_importe'],
            'active' => (bool) $row['activo'],
        ];
    }
}
