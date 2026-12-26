<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripCommercialForecast;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripLegFormalizedChargeLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripLocalityLookup;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripLegCorrectionReason;
use DomainException;

/**
 * Corrige un tramo de un viaje FINALIZADO para errores de carga, con motivo
 * obligatorio y auditoría distinguible de una edición común.
 *
 * La corrección no reabre el viaje, no cambia su estado, no recalcula el
 * regreso planificado y no toca lecturas, combustible, caja ni liquidación.
 * Se bloquea si el tramo está anulado, si ya está vinculado a un comprobante
 * de Facturación, si la liquidación del chofer está pagada o si el tramo tiene
 * un cargo formalizado en la cuenta corriente del cliente.
 */
final class CorrectTripLeg
{
    public const PERMISSION = 'viajes.operar';

    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripLegRepository $legs,
        private readonly TripDirectoryLookup $directory,
        private readonly TripLocalityLookup $localities,
        private readonly TripsUnitOfWork $unitOfWork,
        private readonly EstadoFacturacionDeViaje $estadoFacturacion,
        private readonly TripSettlementPaymentRepository $payments,
        private readonly TripLegFormalizedChargeLookup $formalizedCharges,
        private readonly ?TripCommercialForecast $forecast = null,
        private readonly ?TripLegCommercialLookup $commercial = null,
    ) {
    }

    public function execute(ActorContext $actor, CorrectTripLegCommand $command): void
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $reason = TripLegCorrectionReason::desdeString($command->reason);
        $legCommand = $command->leg;

        if ($legCommand->invoiceProvided && ! $this->directory->currencyExists($legCommand->currency)) {
            throw new DomainException('La moneda elegida no está disponible.');
        }
        $liquidation = $legCommand->liquidation();
        if (! $this->directory->currencyExists($liquidation->currency())) {
            throw new DomainException('La moneda de liquidación elegida no está disponible.');
        }
        if ($legCommand->customerId === null) {
            throw new DomainException('Elegí un cliente para el tramo.');
        }
        if (! $this->directory->customerExists($companyId, $legCommand->customerId)) {
            throw new DomainException('El cliente elegido no existe o está inactivo.');
        }
        $origin = $this->locality($legCommand->originLocalityId);
        $destination = $this->locality($legCommand->destinationLocalityId);

        $this->unitOfWork->transactional(function () use ($actor, $command, $legCommand, $companyId, $branchIds, $origin, $destination, $liquidation, $reason): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $legCommand->tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            if ($trip->status() !== Trip::FINALIZADO) {
                throw new DomainException('Solo se pueden corregir tramos de un viaje finalizado.');
            }
            if ($this->legs->isAnnulled($trip->companyId(), $legCommand->tripId, $command->legId)) {
                throw new DomainException('El tramo está anulado: no se puede corregir.');
            }
            if (! $this->legs->belongsToTrip($trip->companyId(), $legCommand->tripId, $command->legId)) {
                throw new DomainException('El tramo solicitado no pertenece a este viaje.');
            }
            if ($this->estadoFacturacion->porTramos($trip->companyId(), [$command->legId]) !== []) {
                throw new DomainException('El tramo ya está vinculado a un comprobante de facturación: no se puede corregir.');
            }
            if ($this->payments->activeForTrip($companyId, $legCommand->tripId) !== null) {
                throw new DomainException('La liquidación del chofer de este viaje está pagada: no se pueden corregir sus tramos.');
            }
            if ($this->formalizedCharges->hasActiveCharge($trip->companyId(), $command->legId)) {
                throw new DomainException('El tramo tiene un cargo formalizado en la cuenta corriente del cliente: anulá el cargo antes de corregirlo.');
            }

            // La pantalla del viaje no envía el flete de facturación: se conserva.
            $guardado = $legCommand->invoiceProvided
                ? null
                : $this->commercial?->find($trip->companyId(), $legCommand->tripId, $command->legId);
            $leg = new TripLeg(
                $origin['name'],
                $destination['name'],
                $legCommand->invoiceKeeping($guardado),
                $liquidation,
                $legCommand->kilometers,
                $legCommand->customerId,
                $legCommand->notes,
                $legCommand->originDestinationCode,
                $legCommand->tonnes,
                $legCommand->originLocalityId,
                $legCommand->destinationLocalityId,
                $legCommand->startDate,
                $legCommand->endDate,
                $legCommand->liquidationBasis(),
            );

            // A diferencia de la edición abierta, la corrección no sincroniza
            // el regreso planificado ni guarda el viaje: no debe cambiar su
            // estado ni su fecha de regreso.
            $this->legs->correct(
                $trip->companyId(),
                $trip->branchId(),
                $legCommand->tripId,
                $command->legId,
                $leg,
                $actor->userId(),
                $reason->valor(),
            );
            // Cambiar cliente, moneda, flete o cotización reemplaza la deuda prevista (#589).
            $this->forecast?->legChanged($actor, $trip->companyId(), $command->legId);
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

    /** @return array{id:int,name:string,label:string} */
    private function locality(?int $localityId): array
    {
        $locality = $localityId === null ? null : $this->localities->find($localityId);
        if ($locality === null) {
            throw new DomainException('Elegí una localidad de origen y otra de destino para el tramo.');
        }

        return $locality;
    }
}
