<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use DateTimeImmutable;
use DomainException;

/**
 * Completa la fecha de fin faltante de un tramo de un viaje FINALIZADO.
 *
 * La fecha no mueve importes, pagos, cargos ni lecturas: por eso no se bloquea
 * porque la liquidación esté pagada o el cargo formalizado, ni recalcula el
 * pronóstico de deuda. Un tramo ya vinculado a un comprobante sí queda fuera,
 * y si ya tiene fecha de fin corresponde «Corregir tramo».
 */
final class CompleteTripLegEndDate
{
    public const PERMISSION = 'viajes.operar';
    public const REASON = 'Carga de la fecha de fin faltante';

    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripLegRepository $legs,
        private readonly TripLegCommercialLookup $commercial,
        private readonly TripsUnitOfWork $unitOfWork,
        private readonly EstadoFacturacionDeViaje $estadoFacturacion,
    ) {
    }

    public function execute(ActorContext $actor, int $tripId, int $legId, DateTimeImmutable $endDate): void
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }
        if ($tripId <= 0 || $legId <= 0) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $day = $endDate->setTime(0, 0);

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $legId, $day): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            if ($trip->status() !== Trip::FINALIZADO) {
                throw new DomainException('Solo se pueden corregir tramos de un viaje finalizado.');
            }
            if ($this->legs->isAnnulled($trip->companyId(), $tripId, $legId)) {
                throw new DomainException('El tramo está anulado: no se puede corregir.');
            }
            if (! $this->legs->belongsToTrip($trip->companyId(), $tripId, $legId)) {
                throw new DomainException('El tramo solicitado no pertenece a este viaje.');
            }
            if ($this->estadoFacturacion->porTramos($trip->companyId(), [$legId]) !== []) {
                throw new DomainException('El tramo ya está vinculado a un comprobante de facturación: no se puede corregir.');
            }

            $leg = $this->commercial->find($trip->companyId(), $tripId, $legId);
            if ($leg === null) {
                throw new DomainException('El tramo solicitado no pertenece a este viaje.');
            }
            if ($leg->endDate !== null) {
                throw new DomainException('El tramo ya tiene fecha de fin. Para cambiarla usá «Corregir tramo».');
            }

            $start = $leg->startDate !== null
                ? $leg->startDate->setTime(0, 0)
                : $trip->actualDeparture()?->setTime(0, 0);
            if ($start !== null && $day < $start) {
                throw new DomainException(
                    $leg->startDate !== null
                        ? 'La fecha de fin no puede ser anterior a la fecha de inicio del tramo (' . $start->format('d/m/Y') . ').'
                        : 'La fecha de fin no puede ser anterior a la salida real del viaje (' . $start->format('d/m/Y') . ').',
                );
            }
            $return = $trip->actualReturn()?->setTime(0, 0);
            if ($return !== null && $day > $return) {
                throw new DomainException(
                    'La fecha de fin no puede ser posterior al regreso real del viaje (' . $return->format('d/m/Y') . ').',
                );
            }

            $updated = $this->legs->completeEndDate(
                $trip->companyId(),
                $trip->branchId(),
                $tripId,
                $legId,
                $day,
                $actor->userId(),
                self::REASON,
            );
            if (! $updated) {
                throw new DomainException('El tramo ya tiene fecha de fin. Para cambiarla usá «Corregir tramo».');
            }
        });
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission(self::PERMISSION)) {
            throw new DomainException('No tenés permiso para corregir tramos de viajes.');
        }

        return $companyId;
    }
}
