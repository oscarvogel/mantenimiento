<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\DriverAccountReadModel;

/**
 * Resuelve qué empleados, entre los indicados, tienen cuenta corriente de
 * chofer en el alcance del usuario. Usa el mismo permiso y alcance que el
 * listado y el detalle, sin cargar las cuentas completas.
 */
final class ListDriverAccountEmployeeIds
{
    public function __construct(private readonly DriverAccountReadModel $readModel)
    {
    }

    /**
     * @param list<int> $employeeIds
     * @return list<int>
     */
    public function execute(ActorContext $actor, array $employeeIds): array
    {
        $companyId = DriverAccountAccess::company($actor);
        $branchIds = DriverAccountAccess::branches($actor);
        if ($branchIds === []) {
            return [];
        }

        $ids = [];
        foreach ($employeeIds as $employeeId) {
            $id = (int) $employeeId;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        return $this->readModel->employeesWithDriverAccount($companyId, $branchIds, array_values($ids));
    }
}
