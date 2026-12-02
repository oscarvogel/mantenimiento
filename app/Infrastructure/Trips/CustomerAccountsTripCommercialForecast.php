<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\CustomerAccounts\LegForecastReconciler;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\TripCommercialForecast;

/** Adaptador: el aviso de Viajes actualiza la deuda prevista de la cuenta corriente (#589). */
final class CustomerAccountsTripCommercialForecast implements TripCommercialForecast
{
    public function __construct(private readonly LegForecastReconciler $reconciler)
    {
    }

    public function legChanged(ActorContext $actor, int $companyId, int $legId): void
    {
        $this->reconciler->reconcileLeg($actor, $companyId, $legId);
    }

    public function tripChanged(ActorContext $actor, int $companyId, int $tripId): void
    {
        $this->reconciler->reconcileTrip($actor, $companyId, $tripId);
    }
}
