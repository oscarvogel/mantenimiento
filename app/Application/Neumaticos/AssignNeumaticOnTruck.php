<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Assets\Port\EquipmentAssemblyCatalog;
use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticAxleConfigurationRepository;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Domain\Neumaticos\NeumaticPosition;
use DomainException;

/**
 * Asigna un neumático disponible a una posición libre del camión o de uno de
 * sus semis vigentes desde la pantalla de Armado.
 *
 * No duplica reglas de colocación: valida la composición del camión, la
 * posición contra la configuración de ejes del equipo destino y delega la
 * asignación real en `MountNeumatic` (estado, ocupación, sucursal, depósito,
 * lectura y transacción). El km lo informa el operador desde la unidad; la
 * fecha la toma el reloj de `MountNeumatic`. Si el semi destino no controla
 * km y el camión sí, la lectura se registra en el camión.
 */
final class AssignNeumaticOnTruck
{
    public function __construct(
        private readonly EquipmentAssemblyCatalog $fleet,
        private readonly NeumaticAxleConfigurationRepository $configurations,
        private readonly MountNeumatic $mount,
    ) {
    }

    /**
     * @return array{equipment: string, position: string, movedToBranch: bool, depositExits: int}
     */
    public function execute(
        ActorContext $actor,
        int $tractorId,
        int $equipmentId,
        int $neumaticId,
        int $axle,
        string $side,
        string $slot,
        int $kilometers,
    ): array {
        $access = NeumaticAccess::require($actor, NeumaticAccess::OPERATE, 'No tenés permiso para asignar neumáticos en el armado.');
        if ($kilometers < 0) {
            throw new DomainException('Los km de la unidad no pueden ser negativos.');
        }

        $tractor = $tractorId > 0
            ? $this->fleet->assemblyEquipmentById($access->companyId, $tractorId, $access->branchIds)
            : null;
        if ($tractor === null || ! $tractor['tractor']) {
            throw new DomainException('El camión no existe, no está activo o no está autorizado.');
        }

        $trailers = $this->fleet->activeTrailersByTractor($access->companyId, [$tractorId], $access->branchIds)[$tractorId] ?? [];
        $destinationTrailer = null;
        foreach ($trailers as $trailer) {
            if ((int) $trailer['id'] === $equipmentId) {
                $destinationTrailer = $trailer;
                break;
            }
        }
        $isTrailer = $destinationTrailer !== null;
        if ($equipmentId !== $tractorId && ! $isTrailer) {
            throw new DomainException('El equipo elegido no pertenece al camión seleccionado.');
        }

        $destination = $equipmentId === $tractorId ? $tractor : $destinationTrailer;
        $readingEquipmentId = null;
        if (! (bool) $destination['controlsKm']) {
            if ($isTrailer && (bool) $tractor['controlsKm']) {
                $readingEquipmentId = $tractorId;
            } else {
                throw new DomainException('La unidad no controla kilometraje y no hay un camión que pueda registrar la lectura.');
            }
        }

        $position = new NeumaticPosition($axle, $side, $slot);
        $layout = $this->configurations->forEquipment($access->companyId, $equipmentId)
            ?? NeumaticAxleLayout::suggested($isTrailer);
        if (! $layout->allows($position)) {
            throw new DomainException('La posición no pertenece a la configuración de ejes del equipo.');
        }

        return $this->mount->execute($actor, new MountNeumaticCommand(
            $neumaticId,
            $equipmentId,
            $axle,
            $side,
            $slot,
            $kilometers,
            readingEquipmentId: $readingEquipmentId,
        ));
    }
}
