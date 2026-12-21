<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Assets\Port\EquipmentAssemblyCatalog;
use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticAssemblyReadModel;
use App\Application\Neumaticos\Port\NeumaticAxleConfigurationRepository;
use App\Application\Neumaticos\Port\NeumaticsUnitOfWork;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Domain\Neumaticos\NeumaticPosition;
use DomainException;

/**
 * Guarda la configuración de ejes de un camión o semi de forma atómica.
 *
 * No permite guardar una configuración que deje un neumático colocado en una
 * posición que ya no admite: nombra el neumático y la posición y no borra
 * colocaciones.
 */
final class SaveNeumaticAxleConfiguration
{
    public function __construct(
        private readonly EquipmentAssemblyCatalog $fleet,
        private readonly NeumaticAssemblyReadModel $assembly,
        private readonly NeumaticAxleConfigurationRepository $configurations,
        private readonly NeumaticsUnitOfWork $unitOfWork,
    ) {
    }

    /**
     * @return array{equipment: string, axleCount: int}
     */
    public function execute(ActorContext $actor, int $equipmentId, NeumaticAxleLayout $layout): array
    {
        $access = NeumaticAccess::require($actor, NeumaticAccess::OPERATE, 'No tenés permiso para configurar los ejes del armado.');

        return $this->unitOfWork->transactional(function () use ($access, $actor, $equipmentId, $layout): array {
            $equipment = $equipmentId > 0
                ? $this->fleet->assemblyEquipmentById($access->companyId, $equipmentId, $access->branchIds)
                : null;
            if ($equipment === null) {
                throw new DomainException('El equipo no existe, no está activo o no está autorizado.');
            }
            if (! $equipment['tractor'] && ! $equipment['trailer']) {
                throw new DomainException('Solo se pueden configurar los ejes de un camión o un semirremolque.');
            }

            $placements = $this->assembly->activePlacements($access->companyId, [$equipmentId])[$equipmentId] ?? [];
            foreach ($placements as $placement) {
                $position = new NeumaticPosition(
                    (int) $placement['axle'],
                    (string) $placement['side'],
                    (string) $placement['slot'],
                );
                if (! $layout->allows($position)) {
                    throw new DomainException(sprintf(
                        'No se puede guardar: el neumático %s está en %s y quedaría fuera de la configuración.',
                        (string) $placement['number'],
                        $position->spotLabel(),
                    ));
                }
            }

            $this->configurations->replace($access->companyId, $equipmentId, $layout, $actor->userId());

            return [
                'equipment' => (string) $equipment['label'],
                'axleCount' => $layout->axleCount(),
            ];
        });
    }
}
