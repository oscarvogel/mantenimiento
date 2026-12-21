<?php

declare(strict_types=1);

namespace Tests\Support\Neumaticos;

use App\Application\Assets\Port\EquipmentAssemblyCatalog;
use App\Application\Assets\Port\EquipmentFleetCatalog;
use App\Application\Neumaticos\Port\NeumaticAssemblyReadModel;
use App\Application\Neumaticos\Port\NeumaticAxleConfigurationRepository;
use App\Application\Neumaticos\Port\NeumaticBranchScope;
use App\Application\Neumaticos\Port\NeumaticsUnitOfWork;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use Throwable;

/**
 * Dobles en memoria de los puertos del armado de neumáticos: configuración
 * de ejes, read model de posiciones/disponibles, catálogo de composición de
 * camión y scope de sucursales. También sirve como unidad de trabajo para
 * probar el reemplazo atómico de la configuración.
 */
final class InMemoryNeumaticAssembly implements
    NeumaticAxleConfigurationRepository,
    NeumaticAssemblyReadModel,
    EquipmentAssemblyCatalog,
    EquipmentFleetCatalog,
    NeumaticBranchScope,
    NeumaticsUnitOfWork
{
    public int $companyId = 7;
    public int $commits = 0;
    public int $rollbacks = 0;

    /** @var array<int, NeumaticAxleLayout> */
    public array $layouts = [];

    /** @var list<array{companyId: int, equipmentId: int, layout: NeumaticAxleLayout, actorUserId: int}> */
    public array $replaces = [];

    /** @var array<int, list<array<string, mixed>>> */
    public array $placements = [];

    /** @var list<array{id: int, number: string, status: string, branchId: int, branchName: string}> */
    public array $available = [];

    /** @var list<array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}> */
    public array $tractors = [];

    /** @var array<int, list<array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}>> */
    public array $trailers = [];

    /** @var array<int, array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool, tractor: bool, trailer: bool}> */
    public array $equipment = [];

    /** @var list<array{id: int, companyId: int, name: string}> */
    public array $branches = [];

    public function forEquipment(int $companyId, int $equipmentId): ?NeumaticAxleLayout
    {
        return $companyId === $this->companyId ? ($this->layouts[$equipmentId] ?? null) : null;
    }

    public function replace(int $companyId, int $equipmentId, NeumaticAxleLayout $layout, int $actorUserId): void
    {
        if ($companyId !== $this->companyId) {
            return;
        }
        $this->layouts[$equipmentId] = $layout;
        $this->replaces[] = [
            'companyId' => $companyId,
            'equipmentId' => $equipmentId,
            'layout' => $layout,
            'actorUserId' => $actorUserId,
        ];
    }

    public function activePlacements(int $companyId, array $equipmentIds): array
    {
        if ($companyId !== $this->companyId) {
            return [];
        }
        $result = [];
        foreach ($equipmentIds as $equipmentId) {
            if (($this->placements[(int) $equipmentId] ?? []) !== []) {
                $result[(int) $equipmentId] = $this->placements[(int) $equipmentId];
            }
        }

        return $result;
    }

    public function available(int $companyId, ?array $branchIds): array
    {
        if ($companyId !== $this->companyId || $branchIds === []) {
            return [];
        }

        return array_values(array_filter(
            $this->available,
            static fn (array $item): bool => $branchIds === null || in_array($item['branchId'], $branchIds, true),
        ));
    }

    public function activeTractors(int $companyId, ?array $branchIds): array
    {
        if ($companyId !== $this->companyId || $branchIds === []) {
            return [];
        }

        return array_values(array_filter(
            $this->tractors,
            static fn (array $item): bool => $branchIds === null || in_array($item['branchId'], $branchIds, true),
        ));
    }

    public function activeTrailersByTractor(int $companyId, array $tractorIds, ?array $branchIds): array
    {
        if ($companyId !== $this->companyId || $branchIds === []) {
            return [];
        }
        $result = [];
        foreach ($tractorIds as $tractorId) {
            $trailers = array_values(array_filter(
                $this->trailers[(int) $tractorId] ?? [],
                static fn (array $item): bool => $branchIds === null || in_array($item['branchId'], $branchIds, true),
            ));
            if ($trailers !== []) {
                $result[(int) $tractorId] = $trailers;
            }
        }

        return $result;
    }

    public function assemblyEquipmentById(int $companyId, int $equipmentId, ?array $branchIds): ?array
    {
        if ($companyId !== $this->companyId || $branchIds === []) {
            return null;
        }
        $item = $this->equipment[$equipmentId] ?? null;
        if ($item === null) {
            return null;
        }
        if ($branchIds !== null && ! in_array($item['branchId'], $branchIds, true)) {
            return null;
        }

        return $item;
    }

    public function activeEquipment(int $companyId, ?array $branchIds): array
    {
        if ($companyId !== $this->companyId || $branchIds === []) {
            return [];
        }

        return array_values(array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'branchId' => $item['branchId'],
                'label' => $item['label'],
                'plate' => $item['plate'],
                'code' => $item['code'],
            ],
            array_filter(
                $this->equipment,
                static fn (array $item): bool => $branchIds === null || in_array($item['branchId'], $branchIds, true),
            ),
        ));
    }

    public function activeEquipmentById(int $companyId, int $equipmentId): ?array
    {
        if ($companyId !== $this->companyId) {
            return null;
        }
        $item = $this->equipment[$equipmentId] ?? null;

        return $item === null ? null : [
            'id' => $item['id'],
            'branchId' => $item['branchId'],
            'label' => $item['label'],
            'plate' => $item['plate'],
            'code' => $item['code'],
        ];
    }

    public function isActiveInCompany(int $companyId, int $branchId): bool
    {
        foreach ($this->branches as $branch) {
            if ($branch['id'] === $branchId && $branch['companyId'] === $companyId) {
                return true;
            }
        }

        return false;
    }

    public function activeBranches(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $result = [];
        foreach ($this->branches as $branch) {
            if ($branch['companyId'] !== $companyId) {
                continue;
            }
            if ($branchIds !== null && ! in_array($branch['id'], $branchIds, true)) {
                continue;
            }
            $result[] = ['id' => $branch['id'], 'name' => $branch['name']];
        }

        return $result;
    }

    public function transactional(callable $operation): mixed
    {
        $layouts = $this->layouts;
        $replaces = $this->replaces;
        try {
            $result = $operation();
        } catch (Throwable $exception) {
            $this->layouts = $layouts;
            $this->replaces = $replaces;
            $this->rollbacks++;

            throw $exception;
        }
        $this->commits++;

        return $result;
    }
}
