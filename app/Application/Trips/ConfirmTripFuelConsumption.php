<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\FuelConsumptionReportReader;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripCostRepository;
use App\Application\Trips\Port\TripFleetLookup;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripFuelDestination;
use App\Domain\Trips\TripFuelLoad;
use App\Domain\Trips\TripMoney;
use DateTimeImmutable;
use DomainException;

/**
 * Importa en el viaje las filas que la vista previa marcó como importables.
 *
 * Vuelve a leer el archivo y a clasificar dentro de la transacción: si entre
 * la vista previa y la confirmación alguien cargó la misma carga, se omite en
 * lugar de duplicarla. No importa el odómetro del reporte.
 */
final class ConfirmTripFuelConsumption
{
    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripFleetLookup $fleet,
        private readonly TripCostRepository $costs,
        private readonly FuelConsumptionReportReader $reader,
        private readonly TripClock $clock,
        private readonly TripFuelConsumptionImportPlanner $planner,
        private readonly TripsUnitOfWork $unitOfWork,
    ) {
    }

    /**
     * @return array{imported:int,skipped:int,liters:float,amount:float,plate:string,range:array<string,string>}
     */
    public function execute(ActorContext $actor, int $tripId, string $path): array
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        // La lectura del XLSX es lenta y no necesita la transacción abierta.
        $rows = $this->reader->read($path);

        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $rows): array {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            if (! in_array($trip->status(), [Trip::PLANIFICADO, Trip::EN_CURSO], true)) {
                throw new DomainException('No se puede importar combustible en un viaje cancelado o finalizado.');
            }

            $plate = $this->truckPlate($companyId, $trip);
            $existing = $this->costs->fuelLoadsForDuplicateCheck($trip->id() ?? 0, $companyId);
            $plan = $this->planner->plan($trip, $plate, $rows, $existing, $this->clock->now());

            $imported = 0;
            $liters = 0.0;
            $amount = 0.0;
            foreach ($plan['rows'] as $row) {
                if (! $row['importable']) {
                    continue;
                }

                $load = new TripFuelLoad(
                    new DateTimeImmutable((string) $row['fecha_iso']),
                    (float) $row['litros'],
                    new TripMoney((float) $row['importe'], 'ARS', 1.0),
                    null,
                    $this->nullableText((string) $row['estacion']),
                    $this->nullableText((string) $row['comprobante']),
                    $this->notes($row),
                    TripFuelDestination::from((string) $row['destino']),
                );
                $this->costs->addFuel(
                    $trip->id() ?? 0,
                    $companyId,
                    $trip->branchId(),
                    $load,
                    $actor->userId(),
                );
                $imported++;
                $liters += (float) $row['litros'];
                $amount += (float) $row['importe'];
            }

            return [
                'imported' => $imported,
                'skipped' => count($plan['rows']) - $imported,
                'liters' => round($liters, 2),
                'amount' => round($amount, 2),
                'plate' => $plate,
                'range' => $plan['range'],
            ];
        });
    }

    /** @param array<string,mixed> $row */
    private function notes(array $row): string
    {
        $parts = ['Importado del reporte de consumos.'];
        if ((string) $row['producto'] !== '') {
            $parts[] = 'Producto: ' . (string) $row['producto'] . '.';
        }
        if ((string) $row['conductor'] !== '') {
            $parts[] = 'Conductor: ' . (string) $row['conductor'] . '.';
        }
        if ((string) ($row['referencia'] ?? '') !== '') {
            $parts[] = (string) $row['referencia'] . '.';
        }
        $parts[] = 'Línea ' . (int) $row['linea'] . ' del reporte.';

        return mb_substr(implode(' ', $parts), 0, 500);
    }

    private function nullableText(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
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
