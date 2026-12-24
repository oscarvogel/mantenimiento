<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

/**
 * Lectura por lotes de la cuenta corriente del chofer (etapa 1, solo consulta).
 *
 * Devuelve en una sola carga los choferes del alcance y los viajes con todo lo
 * necesario para armar la cuenta con el mismo cálculo que la liquidación del
 * viaje. La cantidad de consultas no crece con la cantidad de viajes.
 */
interface DriverAccountReadModel
{
    /**
     * @param list<int>|null $branchIds `null` = todas las sucursales de la empresa.
     * @return array{
     *     company_default_percentage: float|null,
     *     drivers: list<array<string,mixed>>,
     *     trips: list<array<string,mixed>>
     * }
     */
    public function load(int $companyId, ?array $branchIds): array;

    /**
     * IDs de empleados, entre los indicados, que tienen cuenta corriente de
     * chofer en el alcance (viaje con asignación CHOFER o pago activo).
     * Es una consulta liviana: no carga las cuentas ni los viajes completos.
     *
     * @param list<int>|null $branchIds `null` = todas las sucursales de la empresa.
     * @param list<int> $employeeIds
     * @return list<int>
     */
    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array;
}
