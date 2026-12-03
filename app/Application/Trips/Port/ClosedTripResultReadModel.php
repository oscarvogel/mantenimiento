<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Application\Trips\ClosedTripResultFilters;

interface ClosedTripResultReadModel
{
    /**
     * Viajes FINALIZADOS cerrados en el período, con sus datos crudos.
     *
     * El read model no calcula margen: devuelve fletes, costos, asignaciones y
     * haberes para que la regla de dominio se aplique una sola vez.
     *
     * @param list<int>|null $branchIds
     * @return list<array<string,mixed>>
     */
    public function trips(int $companyId, ?array $branchIds, ClosedTripResultFilters $filters): array;

    /**
     * Opciones de filtro acotadas a la empresa y a las sucursales autorizadas.
     *
     * @param list<int>|null $branchIds
     * @return array{
     *   branches: list<array{id:int,code:string,name:string}>,
     *   equipment: list<array{id:int,label:string,hint:string}>,
     *   drivers: list<array{id:int,label:string}>,
     *   customers: list<array{id:int,label:string}>
     * }
     */
    public function options(int $companyId, ?array $branchIds): array;
}
