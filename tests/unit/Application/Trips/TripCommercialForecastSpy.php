<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\TripCommercialForecast;

/** Registra los avisos de Viajes a la cuenta corriente (#589). */
final class TripCommercialForecastSpy implements TripCommercialForecast
{
    /** @var list<array{0:string,1:int,2:int}> */
    public array $notices = [];

    public function legChanged(ActorContext $actor, int $companyId, int $legId): void
    {
        $this->notices[] = ['leg', $companyId, $legId];
    }

    public function tripChanged(ActorContext $actor, int $companyId, int $tripId): void
    {
        $this->notices[] = ['trip', $companyId, $tripId];
    }
}
