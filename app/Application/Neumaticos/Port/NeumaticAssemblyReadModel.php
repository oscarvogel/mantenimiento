<?php

declare(strict_types=1);

namespace App\Application\Neumaticos\Port;

/**
 * Lecturas de la pantalla de armado de neumáticos del camión y sus semis.
 *
 * `activePlacements` alimenta la grilla con lo que hoy está montado en cada
 * unidad; `available` lista los neumáticos que se pueden asignar en posiciones
 * libres, siempre con el scope de empresa y sucursal que recibe.
 */
interface NeumaticAssemblyReadModel
{
    /**
     * Colocaciones activas de los equipos indicados, agrupadas por equipo.
     *
     * @param list<int> $equipmentIds
     * @return array<int, list<array{
     *     neumaticoId: int,
     *     number: string,
     *     status: string,
     *     axle: int,
     *     side: string,
     *     slot: string,
     *     button: string|null,
     *     mountedAt: string,
     *     mountedKm: int
     * }>>
     */
    public function activePlacements(int $companyId, array $equipmentIds): array;

    /**
     * Neumáticos disponibles para asignar: no colocados, montables, sin baja y
     * de las sucursales del actor. `$branchIds === null` son todas las de la
     * empresa; una lista vacía no devuelve nada.
     *
     * @param list<int>|null $branchIds
     * @return list<array{id: int, number: string, status: string, branchId: int, branchName: string}>
     */
    public function available(int $companyId, ?array $branchIds): array;
}
