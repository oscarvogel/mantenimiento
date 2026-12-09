<?php

declare(strict_types=1);

namespace App\Application\WorkOrders;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\Port\Clock;
use App\Application\WorkOrders\Port\WorkOrderEquipmentDirectory;
use App\Application\WorkOrders\Port\WorkOrderNeumaticLinks;
use App\Application\WorkOrders\Port\WorkOrderNumberGenerator;
use App\Application\WorkOrders\Port\WorkOrderRepository;
use App\Application\WorkOrders\Port\WorkOrderServiceTypes;
use App\Application\WorkOrders\Port\WorkOrderTransaction;
use App\Domain\WorkOrders\WorkOrder;
use DomainException;

/**
 * Abre la orden de trabajo de una gomería en un solo paso.
 *
 * La gomería usa la misma orden que cualquier otro mantenimiento: numera con
 * el generador transaccional, crea el agregado `WorkOrder`, lo emite para que
 * pueda iniciarse y registra el vínculo con el neumático. Nada de eso es un
 * circuito paralelo.
 *
 * El permiso de origen es `neumaticos.operar` porque la operación nace en la
 * ficha del neumático; `ordenes.editar` también se acepta para quien gestiona
 * órdenes directamente. La sucursal de la orden es la del equipo, no la del
 * neumático: si el neumático se movió a un depósito de otra sucursal, la orden
 * igual tiene que quedar en el historial del equipo. Empresa y sucursal se
 * validan contra el actor antes de tocar la base.
 */
final class OpenGomeriaWorkOrder
{
    public function __construct(
        private readonly WorkOrderRepository $workOrders,
        private readonly WorkOrderNumberGenerator $numbers,
        private readonly WorkOrderTransaction $transaction,
        private readonly Clock $clock,
        private readonly WorkOrderNeumaticLinks $links,
        private readonly WorkOrderServiceTypes $serviceTypes,
        private readonly WorkOrderEquipmentDirectory $equipment,
    ) {
    }

    /**
     * @return array{id:int, number:string}
     */
    public function execute(ActorContext $actor, OpenGomeriaWorkOrderCommand $command): array
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null) {
            throw new DomainException('La gomería requiere una cuenta de empresa.');
        }
        if (! $actor->hasPermission('neumaticos.operar') && ! $actor->hasPermission('ordenes.editar')) {
            throw new DomainException('No tenés permiso para abrir una orden de gomería.');
        }
        if ($command->companyId !== $companyId) {
            throw new DomainException('El neumático no pertenece a la empresa activa.');
        }

        // La sucursal de la OT es la del equipo, no la del neumático. El
        // `branchId` del comando queda por compatibilidad, pero no decide.
        $equipment = $this->equipment->find($command->equipmentId);
        if ($equipment === null) {
            throw new DomainException('El equipo no existe o no está autorizado.');
        }
        if ($equipment['companyId'] !== $companyId) {
            throw new DomainException('El equipo no pertenece a la empresa activa.');
        }
        if (! $actor->canAccessBranch($companyId, $equipment['branchId'])) {
            throw new DomainException('La sucursal no pertenece al alcance autorizado.');
        }

        $serviceTypeId = $this->serviceTypes->activeIdByCode($companyId, 'GOMERIA');
        if ($serviceTypeId === null) {
            throw new DomainException('Falta el tipo de servicio Gomería en el catálogo.');
        }

        return $this->transaction->run(function () use ($actor, $command, $serviceTypeId, $equipment): array {
            $now = $this->clock->now();
            if ($command->at > $now) {
                throw new DomainException('La apertura de la OT de gomería no puede tener fecha futura.');
            }
            $number = $this->numbers->next($command->companyId, (int) $command->at->format('Y'));
            $workOrder = WorkOrder::createGomeria(
                $number,
                $command->companyId,
                $equipment['branchId'],
                $command->equipmentId,
                $serviceTypeId,
                null,
                $command->at,
                $command->kilometers,
                $command->reason,
                $actor->userId(),
            );
            // La orden queda emitida para que el taller pueda iniciarla: no hay
            // un circuito de aprobación previo a la gomería.
            $workOrder->authorize($command->at, $actor->userId());
            $id = $this->workOrders->add($workOrder, $actor->userId());
            $this->links->record($command->companyId, $id, $command->neumaticId, $command->reason, $actor->userId());

            return ['id' => $id, 'number' => $number->value()];
        });
    }
}
