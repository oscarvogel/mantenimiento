<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

/**
 * Estado comercial de la cuenta corriente para los tramos de un viaje.
 *
 * Lo consume el panel de cierre del viaje. La cuenta corriente pertenece a otro
 * contexto: Viajes solo pide el estado por tramo y decide qué mostrar según
 * los permisos del actor.
 */
interface TripClosingAccountState
{
    /**
     * @param list<int>|null $branchIds
     * @return array<int,array<string,mixed>> Filas indexadas por `tramo_id`, en el orden del recorrido.
     */
    public function legsForTrip(int $companyId, ?array $branchIds, int $tripId): array;
}
