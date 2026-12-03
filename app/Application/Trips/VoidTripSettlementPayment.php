<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use DomainException;

/**
 * Revierte el pago de la liquidación del chofer.
 *
 * No borra el registro: lo anula con motivo, responsable y fecha. Un pago
 * anulado deja de contar para el badge y para el filtro, pero se conserva en
 * el historial.
 */
final class VoidTripSettlementPayment
{
    public const PERMISSION = MarkTripSettlementPaid::PERMISSION;

    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly TripSettlementPaymentRepository $payments,
        private readonly TripsUnitOfWork $unitOfWork,
    ) {
    }

    public function execute(ActorContext $actor, int $tripId, string $reason): void
    {
        $companyId = $this->company($actor);
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Indicá el motivo para revertir el pago de la liquidación.');
        }
        if (mb_strlen($reason) > 500) {
            throw new DomainException('El motivo de la reversión no puede superar los 500 caracteres.');
        }

        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        $this->unitOfWork->transactional(function () use ($actor, $tripId, $reason, $companyId, $branchIds): void {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }

            $payment = $this->payments->activeForTrip($companyId, $tripId);
            if ($payment === null) {
                throw new DomainException('La liquidación de este viaje no está marcada como pagada.');
            }
            if (! $this->payments->void((int) $payment['id'], $companyId, $actor->userId(), $reason)) {
                throw new DomainException('No se pudo revertir el pago de la liquidación.');
            }
        });
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission(self::PERMISSION)) {
            throw new DomainException('No tenés permiso para revertir el pago de la liquidación del chofer.');
        }

        return $companyId;
    }
}
