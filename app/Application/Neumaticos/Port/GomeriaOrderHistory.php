<?php

declare(strict_types=1);

namespace App\Application\Neumaticos\Port;

/**
 * Órdenes de gomería abiertas para un neumático.
 *
 * Es una lectura del vínculo que custodia WorkOrders; la ficha del neumático
 * la muestra sin consultar tablas de otro contexto desde la presentación.
 */
interface GomeriaOrderHistory
{
    /**
     * @return list<array{id:int, number:string, openedAt:string, status:string}>
     */
    public function forNeumatic(int $companyId, int $neumaticId): array;
}
