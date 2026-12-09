<?php

declare(strict_types=1);

namespace App\Infrastructure\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\GomeriaOrderResult;
use App\Application\Neumaticos\LaunchGomeriaOrderCommand;
use App\Application\Neumaticos\Port\GomeriaOrderLauncher;
use App\Application\WorkOrders\OpenGomeriaWorkOrder;
use App\Application\WorkOrders\OpenGomeriaWorkOrderCommand;

/**
 * Adaptador de `GomeriaOrderLauncher`: traduce el comando de Neumáticos al
 * caso de uso de WorkOrders.
 *
 * El adaptador vive en Infraestructura porque cruza dos contextos; ni el
 * dominio ni los casos de uso conocen al otro lado.
 */
final readonly class CodeIgniterGomeriaOrderLauncher implements GomeriaOrderLauncher
{
    public function __construct(private OpenGomeriaWorkOrder $openGomeriaWorkOrder)
    {
    }

    public function launch(ActorContext $actor, LaunchGomeriaOrderCommand $command): GomeriaOrderResult
    {
        $result = $this->openGomeriaWorkOrder->execute($actor, new OpenGomeriaWorkOrderCommand(
            $command->companyId,
            $command->branchId,
            $command->equipmentId,
            $command->neumaticId,
            $command->reason,
            $command->kilometers,
            $command->at,
        ));

        return new GomeriaOrderResult($result['id'], $result['number']);
    }
}
