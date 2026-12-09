<?php

declare(strict_types=1);

namespace App\Application\Neumaticos\Port;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\GomeriaOrderResult;
use App\Application\Neumaticos\LaunchGomeriaOrderCommand;

/**
 * Apertura de una orden de trabajo de gomeria.
 *
 * Neumaticos no crea ordenes: pide que WorkOrders las abra con origen
 * `GOMERIA`. Asi el neumatico queda en un unico historial por equipo y el
 * costo se calcula una sola vez, en el circuito de ordenes.
 */
interface GomeriaOrderLauncher
{
    /**
     * @return GomeriaOrderResult Identificador y número de la orden creada.
     */
    public function launch(ActorContext $actor, LaunchGomeriaOrderCommand $command): GomeriaOrderResult;
}
