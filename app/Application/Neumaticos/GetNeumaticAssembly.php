<?php

declare(strict_types=1);

namespace App\Application\Neumaticos;

use App\Application\Assets\Port\EquipmentAssemblyCatalog;
use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\Port\NeumaticAssemblyReadModel;
use App\Application\Neumaticos\Port\NeumaticAxleConfigurationRepository;
use App\Application\Neumaticos\Port\NeumaticBranchScope;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Domain\Neumaticos\NeumaticStatus;
use DomainException;

/**
 * Lectura del armado de un camión: el tractor y sus semirremolques vigentes,
 * cada uno con su configuración de ejes (guardada o sugerida) y la grilla de
 * posiciones ocupadas/libres. Las colocaciones activas que queden fuera de la
 * configuración se muestran igual, marcadas como fuera de configuración.
 */
final class GetNeumaticAssembly
{
    public function __construct(
        private readonly NeumaticAssemblyReadModel $assembly,
        private readonly NeumaticAxleConfigurationRepository $configurations,
        private readonly EquipmentAssemblyCatalog $fleet,
        private readonly NeumaticBranchScope $branches,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(ActorContext $actor, ?int $tractorId): array
    {
        $access = NeumaticAccess::require($actor, NeumaticAccess::VIEW, 'No tenés permiso para ver neumáticos.');
        $canOperate = $actor->hasPermission(NeumaticAccess::OPERATE);
        $tractors = $this->fleet->activeTractors($access->companyId, $access->branchIds);

        if ($tractorId === null) {
            return [
                'camiones' => $tractors,
                'selectedTractorId' => null,
                'unidades' => [],
                'disponibles' => [],
                'canOperate' => $canOperate,
            ];
        }

        $selected = null;
        foreach ($tractors as $tractor) {
            if ((int) $tractor['id'] === $tractorId) {
                $selected = $tractor;
                break;
            }
        }
        if ($selected === null) {
            throw new DomainException('El camión no existe, no está activo o no está autorizado.');
        }

        $trailers = $this->fleet->activeTrailersByTractor($access->companyId, [$tractorId], $access->branchIds)[$tractorId] ?? [];
        $unitCandidates = [
            $selected + ['isTrailer' => false],
        ];
        foreach ($trailers as $trailer) {
            $unitCandidates[] = $trailer + ['isTrailer' => true];
        }

        $branchNames = [];
        foreach ($this->branches->activeBranches($access->companyId, $access->branchIds) as $branch) {
            $branchNames[(int) $branch['id']] = (string) $branch['name'];
        }

        $placementsByEquipment = $this->assembly->activePlacements(
            $access->companyId,
            array_map(static fn (array $unit): int => (int) $unit['id'], $unitCandidates),
        );
        $available = array_map(static function (array $row): array {
            $status = NeumaticStatus::from((string) $row['status']);

            return [
                'id' => (int) $row['id'],
                'number' => (string) $row['number'],
                'status' => $status->value,
                'statusLabel' => $status->label(),
                'branchId' => (int) $row['branchId'],
                'branchName' => (string) $row['branchName'],
            ];
        }, $this->assembly->available($access->companyId, $access->branchIds));

        $tractorControlsKm = (bool) $selected['controlsKm'];
        $units = [];
        foreach ($unitCandidates as $unit) {
            $configuredLayout = $this->configurations->forEquipment($access->companyId, (int) $unit['id']);
            $layout = $configuredLayout ?? NeumaticAxleLayout::suggested((bool) $unit['isTrailer']);
            $controlsKm = (bool) $unit['controlsKm'];
            $isTrailer = (bool) $unit['isTrailer'];
            $readingFromTractor = $isTrailer && ! $controlsKm && $tractorControlsKm;
            $canRegisterReading = $controlsKm || $readingFromTractor;
            $units[] = [
                'id' => (int) $unit['id'],
                'label' => (string) $unit['label'],
                'branchId' => (int) $unit['branchId'],
                'branchName' => $branchNames[(int) $unit['branchId']] ?? null,
                'kmActual' => $unit['kmActual'],
                'controlsKm' => $controlsKm,
                'canRegisterReading' => $canRegisterReading,
                'readingFromTractor' => $readingFromTractor,
                'readingKm' => $readingFromTractor
                    ? $selected['kmActual']
                    : ($canRegisterReading ? $unit['kmActual'] : null),
                'isTrailer' => $isTrailer,
                'configured' => $configuredLayout !== null,
                'layout' => $layout->axles(),
                'positions' => $this->positions($layout, $placementsByEquipment[(int) $unit['id']] ?? []),
            ];
        }

        return [
            'camiones' => $tractors,
            'selectedTractorId' => $tractorId,
            'unidades' => $units,
            'disponibles' => $available,
            'canOperate' => $canOperate,
        ];
    }

    /**
     * @param list<array{
     *     neumaticoId: int,
     *     number: string,
     *     status: string,
     *     axle: int,
     *     side: string,
     *     slot: string,
     *     button: string|null,
     *     mountedAt: string,
     *     mountedKm: int
     * }> $placements
     * @return list<array<string, mixed>>
     */
    private function positions(NeumaticAxleLayout $layout, array $placements): array
    {
        $occupied = [];
        foreach ($placements as $placement) {
            $occupied[self::spotKey((int) $placement['axle'], (string) $placement['side'], (string) $placement['slot'])] = $placement;
        }

        $positions = [];
        $seen = [];
        foreach ($layout->positions() as $position) {
            $key = self::spotKey($position->axle, $position->side, $position->slot);
            $seen[$key] = true;
            $positions[] = $this->positionPayload($position, $occupied[$key] ?? null, true);
        }

        foreach ($placements as $placement) {
            $key = self::spotKey((int) $placement['axle'], (string) $placement['side'], (string) $placement['slot']);
            if (isset($seen[$key])) {
                continue;
            }
            $position = new NeumaticPosition(
                (int) $placement['axle'],
                (string) $placement['side'],
                (string) $placement['slot'],
                $placement['button'] === null ? null : (string) $placement['button'],
            );
            $positions[] = $this->positionPayload($position, $placement, false);
        }

        return $positions;
    }

    /**
     * @param array<string, mixed>|null $placement
     * @return array<string, mixed>
     */
    private function positionPayload(NeumaticPosition $position, ?array $placement, bool $withinLayout): array
    {
        $tire = null;
        if ($placement !== null) {
            $status = NeumaticStatus::from((string) $placement['status']);
            $tire = [
                'id' => (int) $placement['neumaticoId'],
                'number' => (string) $placement['number'],
                'status' => $status->value,
                'statusLabel' => $status->label(),
            ];
        }

        $labelPosition = $placement !== null && $placement['button'] !== null
            ? new NeumaticPosition($position->axle, $position->side, $position->slot, (string) $placement['button'])
            : $position;

        return [
            'eje' => $position->axle,
            'lado' => $position->side,
            'lugar' => $position->slot,
            'label' => $labelPosition->label(),
            'withinLayout' => $withinLayout,
            'outsideLayout' => ! $withinLayout,
            'occupied' => $placement !== null,
            'tire' => $tire,
        ];
    }

    private static function spotKey(int $axle, string $side, string $slot): string
    {
        return sprintf('%d|%s|%s', $axle, strtoupper($side), strtoupper($slot));
    }
}
