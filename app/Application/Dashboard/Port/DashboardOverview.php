<?php

declare(strict_types=1);

namespace App\Application\Dashboard\Port;

use App\Application\Identity\ActorContext;

interface DashboardOverview
{
    /**
     * Muestra operativa acotada por empresa y sucursales del actor.
     *
     * `equipments` debe incluir, además de id/estado/sucursal/código/patente:
     * `controla_km` y `controla_horas` del tipo de equipo. El control de
     * lecturas se evalúa solo sobre las dimensiones que el tipo controla.
     *
     * @return array<string, mixed>
     */
    public function fetch(ActorContext $actor): array;
}
