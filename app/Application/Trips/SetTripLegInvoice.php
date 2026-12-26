<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripCommercialForecast;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegFormalizedChargeLookup;
use App\Application\Trips\Port\TripLegInvoiceStore;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripLegCorrectionReason;
use DomainException;

/**
 * Carga el flete de facturación de un tramo desde «Resultado para la empresa».
 *
 * La pantalla del viaje se usa para liquidar al chofer y no muestra ni recibe
 * este importe (decisión del cliente, 26/12/2026), así que lo carga quien puede
 * ver el resultado de la empresa. En un viaje finalizado es una corrección: pide
 * motivo y tiene los mismos bloqueos que {@see CorrectTripLeg}.
 */
final class SetTripLegInvoice
{
    public const PERMISSION = GetTripCompanyResult::PERMISSION;

    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripLegRepository $legs,
        private readonly TripLegInvoiceStore $invoices,
        private readonly TripDirectoryLookup $directory,
        private readonly TripsUnitOfWork $unitOfWork,
        private readonly EstadoFacturacionDeViaje $estadoFacturacion,
        private readonly TripSettlementPaymentRepository $payments,
        private readonly TripLegFormalizedChargeLookup $formalizedCharges,
        private readonly ?TripCommercialForecast $forecast = null,
    ) {
    }

    public function execute(ActorContext $actor, SetTripLegInvoiceCommand $command): void
    {
        $companyId = $actor->companyId();
        if ($companyId === null || ! GetTripCompanyResult::canView($actor)) {
            throw new DomainException('No tenés permiso para cargar el flete de facturación.');
        }
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }
        if (! $this->directory->currencyExists($command->invoice->currency())) {
            throw new DomainException('La moneda elegida no está disponible.');
        }

        $this->unitOfWork->transactional(function () use ($actor, $command, $companyId, $branchIds): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $command->tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            if ($trip->status() === Trip::CANCELADO) {
                throw new DomainException('El viaje está cancelado: no se puede cargar el flete de facturación.');
            }
            if (! $this->legs->belongsToTrip($companyId, $command->tripId, $command->legId)) {
                throw new DomainException('El tramo solicitado no pertenece a este viaje o está anulado.');
            }

            $reason = $trip->status() === Trip::FINALIZADO
                ? $this->assertCorrectable($companyId, $command)
                : $this->assertNotBilled($companyId, $command);

            $this->invoices->updateInvoice(
                $companyId,
                $trip->branchId(),
                $command->tripId,
                $command->legId,
                $command->invoice,
                $actor->userId(),
                $reason,
            );
            // Cambiar moneda, flete o cotización reemplaza la deuda prevista (#589).
            $this->forecast?->legChanged($actor, $companyId, $command->legId);
        });
    }

    private function assertNotBilled(int $companyId, SetTripLegInvoiceCommand $command): ?string
    {
        $estado = (new TramoComprometido($this->estadoFacturacion))->deTramo($companyId, $command->legId);
        if ($estado !== null) {
            throw new DomainException('El tramo tiene ' . TramoComprometido::comprobante($estado) . ': no se puede cambiar el flete de facturación.');
        }

        return null;
    }

    private function assertCorrectable(int $companyId, SetTripLegInvoiceCommand $command): string
    {
        $reason = TripLegCorrectionReason::desdeString($command->reason);
        if ($this->estadoFacturacion->porTramos($companyId, [$command->legId]) !== []) {
            throw new DomainException('El tramo ya está vinculado a un comprobante de facturación: no se puede corregir.');
        }
        if ($this->payments->activeForTrip($companyId, $command->tripId) !== null) {
            throw new DomainException('La liquidación del chofer de este viaje está pagada: no se pueden corregir sus tramos.');
        }
        if ($this->formalizedCharges->hasActiveCharge($companyId, $command->legId)) {
            throw new DomainException('El tramo tiene un cargo formalizado en la cuenta corriente del cliente: anulá el cargo antes de corregirlo.');
        }

        return $reason->valor();
    }
}
