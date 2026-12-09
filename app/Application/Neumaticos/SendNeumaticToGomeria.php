<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\GomeriaOrderLauncher;
use App\Application\Neumaticos\Port\NeumaticClock;
use App\Application\Neumaticos\Port\NeumaticRepository;
use App\Application\Neumaticos\Port\NeumaticsUnitOfWork;
use App\Domain\Neumaticos\NeumaticMounting;
use App\Domain\Neumaticos\NeumaticStatus;
use DateTimeImmutable;
use DomainException;

/**
 * Envía un neumático a gomería (`EnviarNeumaticoAGomeriaCommand`).
 *
 * Es un solo paso: si está colocado se extrae con su lectura del equipo, el
 * neumático pasa a `EN_REPARACION` y WorkOrders abre una OT con origen
 * `GOMERIA`. Si ya estaba extraído, la orden va al último equipo del que salió
 * y usa los km de esa extracción, sin inventar una lectura nueva.
 *
 * Todo ocurre en una única transacción: si la OT no se puede abrir, tampoco
 * quedan la extracción, la lectura ni el cambio de estado.
 */
final class SendNeumaticToGomeria
{
    public function __construct(
        private readonly NeumaticRepository $neumatics,
        private readonly NeumaticDetachment $detachment,
        private readonly NeumaticsUnitOfWork $unitOfWork,
        private readonly NeumaticClock $clock,
        private readonly GomeriaOrderLauncher $gomeriaOrders,
    ) {
    }

    /**
     * @return array{workOrderId:int, workOrderNumber:string}
     */
    public function execute(
        ActorContext $actor,
        int $neumaticId,
        string $reason,
        ?int $kilometers = null,
        ?DateTimeImmutable $at = null,
    ): array {
        $access = NeumaticAccess::require($actor, NeumaticAccess::OPERATE, 'No tenés permiso para enviar neumáticos a gomería.');
        if ($neumaticId <= 0) {
            throw new DomainException(NeumaticAccess::NOT_FOUND);
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Indicá el motivo del envío a gomería.');
        }
        if (mb_strlen($reason) > 255) {
            throw new DomainException('El motivo del envío a gomería no puede superar los 255 caracteres.');
        }
        if ($kilometers !== null && $kilometers < 0) {
            throw new DomainException('El kilometraje del equipo no puede ser negativo.');
        }
        $now = $this->clock->now();
        $at ??= $now;
        if ($at > $now) {
            throw new DomainException('El envío a gomería no puede tener fecha futura.');
        }

        return $this->unitOfWork->transactional(function () use ($access, $actor, $neumaticId, $reason, $kilometers, $at): array {
            $neumatic = $this->neumatics->findForUpdate($access->companyId, $access->branchIds, $neumaticId);
            if ($neumatic === null) {
                throw new DomainException(NeumaticAccess::NOT_FOUND);
            }

            if ($neumatic->isMounted()) {
                if ($kilometers === null) {
                    throw new DomainException('Indicá el kilometraje del equipo al enviar el neumático a gomería.');
                }
                $mounting = $neumatic->currentMounting()
                    ?? throw new DomainException('El neumático no está colocado en ningún equipo.');
                $this->detachment->detach($neumatic, $actor, $kilometers, $at, 'Neumático %s extraído para gomería: %s');
                $equipmentId = $mounting->equipmentId;
                $orderKilometers = $kilometers;
            } else {
                $last = $this->lastRemoval($neumatic->mountings());
                if ($last === null) {
                    throw new DomainException('El neumático nunca estuvo colocado en un equipo: no hay a qué equipo asignar la orden de gomería.');
                }
                $equipmentId = $last->equipmentId;
                $orderKilometers = (int) $last->removedKm;
            }

            $neumatic->changeStatus(NeumaticStatus::IN_REPAIR, $at, $reason);
            $this->neumatics->save($neumatic, $actor->userId());

            $order = $this->gomeriaOrders->launch($actor, new LaunchGomeriaOrderCommand(
                $access->companyId,
                $neumatic->branchId(),
                $equipmentId,
                $neumaticId,
                $reason,
                $orderKilometers,
                $at,
            ));

            return ['workOrderId' => $order->id, 'workOrderNumber' => $order->number];
        });
    }

    /**
     * @param list<NeumaticMounting> $mountings
     */
    private function lastRemoval(array $mountings): ?NeumaticMounting
    {
        $last = null;
        foreach ($mountings as $mounting) {
            if (! $mounting->isActive()) {
                $last = $mounting;
            }
        }

        return $last;
    }
}
