<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripReadingRecorder;
use App\Application\Trips\Port\TripsUnitOfWork;
use DateTimeImmutable;
use DomainException;

final class FinishTrip
{
    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripLegRepository $legs,
        private readonly TripReadingRecorder $readings,
        private readonly TripsUnitOfWork $unitOfWork,
        private readonly TripClock $clock,
    ) {
    }

    public function execute(ActorContext $actor, int $tripId, ?DateTimeImmutable $at, int $returnKm): void
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }
        if ($tripId <= 0) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $at, $returnKm): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }

            // El flete de facturación no traba el cierre: lo carga la empresa,
            // también después de cerrar, con SetTripLegInvoice (26/12/2026).
            $missingAmounts = $this->legs->ordersWithMissingLiquidation($trip->companyId(), $tripId);
            if ($missingAmounts !== []) {
                throw new DomainException(
                    'Completá el flete de liquidación de todos los tramos antes de cerrar el viaje. '
                    . 'Faltan los tramos: ' . implode(', ', $missingAmounts) . '.',
                );
            }

            $missingEndDates = $this->legs->ordersWithMissingEndDate($trip->companyId(), $tripId);
            if ($missingEndDates !== []) {
                throw new DomainException(
                    'Cargá la fecha de fin de todos los tramos antes de cerrar el viaje. '
                    . 'Faltan los tramos: ' . implode(', ', $missingEndDates) . '.',
                );
            }

            $returnAt = ($at ?? $this->clock->now())->setTime(0, 0);
            $trip->finish($returnAt, $returnKm);
            $this->trips->save($trip, $actor->userId());
            $this->readings->record(
                $actor,
                $trip->truckId(),
                $returnAt,
                $returnKm,
                'Viaje #' . $trip->number(),
            );
        });
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission('viajes.operar')) {
            throw new DomainException('No tenés permiso para cerrar viajes.');
        }

        return $companyId;
    }
}
