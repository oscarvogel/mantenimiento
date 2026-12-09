<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticClock;
use App\Application\Neumaticos\Port\NeumaticRepository;
use App\Application\Neumaticos\Port\NeumaticsUnitOfWork;
use DateTimeImmutable;
use DomainException;

/**
 * Extrae un neumático del equipo (`ExtraerNeumaticoCommand`) y devuelve el
 * rendimiento de esa colocación.
 *
 * La extracción y la lectura de km del equipo van en la misma transacción.
 * No mueve el neumático a un depósito: a dónde va después (depósito,
 * reparación) es otra decisión del operador.
 */
final class RemoveNeumatic
{
    public function __construct(
        private readonly NeumaticRepository $neumatics,
        private readonly NeumaticDetachment $detachment,
        private readonly NeumaticsUnitOfWork $unitOfWork,
        private readonly NeumaticClock $clock,
    ) {
    }

    /**
     * @return array{kilometers: int|null, reliable: bool, label: string}
     */
    public function execute(ActorContext $actor, int $neumaticId, int $kilometers, ?DateTimeImmutable $at = null): array
    {
        $access = NeumaticAccess::require($actor, NeumaticAccess::OPERATE, 'No tenés permiso para extraer neumáticos.');
        $now = $this->clock->now();
        $at ??= $now;
        if ($at > $now) {
            throw new DomainException('La extracción no puede tener fecha futura.');
        }

        return $this->unitOfWork->transactional(function () use ($access, $actor, $neumaticId, $kilometers, $at): array {
            $neumatic = $neumaticId > 0 ? $this->neumatics->findForUpdate($access->companyId, $access->branchIds, $neumaticId) : null;
            if ($neumatic === null) {
                throw new DomainException(NeumaticAccess::NOT_FOUND);
            }
            $performance = $this->detachment->detach($neumatic, $actor, $kilometers, $at, 'Neumático %s extraído: %s');
            $this->neumatics->save($neumatic, $actor->userId());

            return [
                'kilometers' => $performance->kilometers,
                'reliable' => $performance->reliable,
                'label' => $performance->describe(),
            ];
        });
    }
}
