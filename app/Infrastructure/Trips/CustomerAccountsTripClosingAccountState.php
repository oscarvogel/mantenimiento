<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\CustomerAccounts\Port\CustomerAccountReadModel;
use App\Application\Trips\Port\TripClosingAccountState;

/** Adaptador: expone a Viajes el estado comercial de los tramos de un viaje. */
final class CustomerAccountsTripClosingAccountState implements TripClosingAccountState
{
    public function __construct(private readonly CustomerAccountReadModel $readModel)
    {
    }

    public function legsForTrip(int $companyId, ?array $branchIds, int $tripId): array
    {
        if ($companyId <= 0 || $tripId <= 0 || $branchIds === []) {
            return [];
        }

        return $this->readModel->tripLegs($companyId, $branchIds, $tripId);
    }
}
