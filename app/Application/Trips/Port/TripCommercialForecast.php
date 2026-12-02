<?php

declare(strict_types=1);

namespace App\Application\Trips\Port;

use App\Application\Identity\ActorContext;

/**
 * Contrato de Viajes con la cuenta corriente de clientes (#589): avisa que
 * cambió lo que un tramo le va a cobrar al cliente (alta, edición, anulación
 * del tramo o cancelación del viaje).
 *
 * Se llama **dentro** de la transacción del caso de uso de Viajes: la deuda
 * prevista se actualiza junto con el viaje o no se actualiza ninguno. Viajes
 * no sabe qué hace la cuenta corriente con el aviso.
 */
interface TripCommercialForecast
{
    public function legChanged(ActorContext $actor, int $companyId, int $legId): void;

    public function tripChanged(ActorContext $actor, int $companyId, int $tripId): void;
}
