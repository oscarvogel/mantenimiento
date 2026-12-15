<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\CustomerAccounts\Port\CustomerAccountRepository;
use App\Application\Trips\Port\TripLegFormalizedChargeLookup;
use App\Domain\CustomerAccounts\LegForecast;

/** Adaptador: responde con los puertos de la cuenta corriente si el tramo tiene un cargo vigente. */
final class CustomerAccountsTripLegFormalizedChargeLookup implements TripLegFormalizedChargeLookup
{
    public function __construct(private readonly CustomerAccountRepository $accounts)
    {
    }

    public function hasActiveCharge(int $companyId, int $legId): bool
    {
        if ($companyId <= 0 || $legId <= 0) {
            return false;
        }

        return $this->accounts->hasActiveCharge($companyId, LegForecast::keyFor($legId));
    }
}
