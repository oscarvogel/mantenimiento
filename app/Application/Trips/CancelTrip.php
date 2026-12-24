<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripCommercialForecast;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripsUnitOfWork;
use DomainException;

final class CancelTrip
{
    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripsUnitOfWork $unitOfWork,
        private readonly TramoComprometido $comprometidos,
        private readonly TripLegCommercialLookup $commercial,
        private readonly ?TripCommercialForecast $forecast = null,
    ) {
    }

    public function execute(ActorContext $actor, int $tripId, string $reason): void
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $reason): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            $tramosVigentes = $this->commercial->activeLegIds($trip->companyId(), $tripId);
            $bloqueo = $this->comprometidos->primero($trip->companyId(), $tramosVigentes);
            if ($bloqueo !== null) {
                throw new DomainException($this->compromisoMessage($bloqueo));
            }
            $trip->cancel($reason);
            $this->trips->save($trip, $actor->userId());
            // Un viaje cancelado deja de prever deuda en todos sus tramos (#589).
            $this->forecast?->tripChanged($actor, $companyId, $tripId);
        });
    }

    private function compromisoMessage(EstadoTramoFacturado $estado): string
    {
        $comprobante = TramoComprometido::comprobante($estado);
        if (TramoComprometido::esPendiente($estado)) {
            return 'El viaje tiene un tramo con ' . $comprobante . ': no se puede cancelar; primero consultá su estado en Facturación.';
        }

        return 'El viaje tiene un tramo facturado en ' . $comprobante . ': no se puede cancelar.';
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission('viajes.operar')) {
            throw new DomainException('No tenés permiso para cancelar viajes.');
        }

        return $companyId;
    }
}
