<?php

declare(strict_types=1);

namespace App\Application\Dashboard\Port;

use App\Application\Identity\ActorContext;

interface DashboardLatestReadings
{
    /**
     * Última fecha de lectura por dimensión controlable, indexada por equipo.
     * Una lectura que solo trae horas no completa `km` y viceversa.
     *
     * @return array<int, array{km:?string,horas:?string}>
     */
    public function byEquipment(ActorContext $actor): array;
}
