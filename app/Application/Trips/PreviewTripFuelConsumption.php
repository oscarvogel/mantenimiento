<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\FuelConsumptionReportReader;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripCostRepository;
use App\Application\Trips\Port\TripFleetLookup;
use App\Domain\Trips\Trip;
use DomainException;

/**
 * Prepara la vista previa de una importación de consumos desde la ficha del
 * viaje. No guarda nada: sólo lee el archivo y clasifica cada fila.
 */
final class PreviewTripFuelConsumption
{
    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripFleetLookup $fleet,
        private readonly TripCostRepository $costs,
        private readonly FuelConsumptionReportReader $reader,
        private readonly TripClock $clock,
        private readonly TripFuelConsumptionImportPlanner $planner,
    ) {
    }

    /** @return array<string,mixed> */
    public function execute(ActorContext $actor, int $tripId, string $path): array
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
        if ($trip === null) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }
        if (! in_array($trip->status(), [Trip::PLANIFICADO, Trip::EN_CURSO], true)) {
            throw new DomainException('No se puede importar combustible en un viaje cancelado o finalizado.');
        }

        $plate = $this->truckPlate($companyId, $trip);
        $rows = $this->reader->read($path);
        $existing = $this->costs->fuelLoadsForDuplicateCheck($trip->id() ?? 0, $companyId);

        return $this->planner->plan($trip, $plate, $rows, $existing, $this->clock->now());
    }

    private function truckPlate(int $companyId, Trip $trip): string
    {
        $equipment = $this->fleet->equipment($companyId, $trip->truckId());
        $plate = trim((string) ($equipment['plate'] ?? ''));
        if ($plate === '') {
            throw new DomainException('El camión del viaje no tiene patente cargada; no se puede comparar el reporte.');
        }

        return $plate;
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission('viajes.operar')) {
            throw new DomainException('No tenés permiso para importar combustible de viajes.');
        }

        return $companyId;
    }
}
