<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripSettlementPayment;
use DateTimeImmutable;
use DomainException;

/**
 * Marca como pagada la liquidación del chofer de un viaje.
 *
 * El importe sale de la liquidación que ya calcula {@see GetOperationalTrip};
 * no se recibe del navegador. Se congela el desglose para que el comprobante
 * sea reproducible. La operación exige viaje Finalizado y un chofer
 * responsable, que son las mismas condiciones de una liquidación definitiva.
 */
final class MarkTripSettlementPaid
{
    public const PERMISSION = 'viajes.liquidar';

    public function __construct(
        private readonly OperationalTripRepository $trips,
        private readonly GetOperationalTrip $detail,
        private readonly TripSettlementPaymentRepository $payments,
        private readonly TripsUnitOfWork $unitOfWork,
    ) {
    }

    public function execute(ActorContext $actor, MarkTripSettlementPaidCommand $command): int
    {
        $companyId = $this->company($actor);
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        if ($branchIds === []) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        return $this->unitOfWork->transactional(function () use ($actor, $command, $companyId, $branchIds): int {
            $trip = $this->trips->findForUpdate($companyId, $branchIds, $command->tripId);
            if ($trip === null) {
                throw new DomainException('El viaje solicitado no existe o no está autorizado.');
            }
            if ($trip->status() !== Trip::FINALIZADO) {
                throw new DomainException('Solo se puede marcar como pagada la liquidación de un viaje finalizado.');
            }
            if ($this->payments->activeForTrip($companyId, $command->tripId) !== null) {
                throw new DomainException('La liquidación de este viaje ya está marcada como pagada.');
            }

            $detail = $this->detail->execute($actor, $command->tripId);
            $settlement = $detail['settlement'] ?? null;
            if (! is_array($settlement)) {
                throw new DomainException('La liquidación del chofer todavía no está disponible: revisá el chofer responsable, su porcentaje y las bases de los tramos.');
            }

            $driverId = (int) ($settlement['driver_id'] ?? 0);
            if ($driverId <= 0) {
                throw new DomainException('La liquidación necesita un chofer responsable para poder pagarse.');
            }

            // «Anticipos» son los adelantos de sueldo (RETIRO); «caja» es el
            // saldo del viaje, sin los adelantos de sueldo.
            $advances = 0.0;
            foreach ($detail['cashMovements'] ?? [] as $movement) {
                if ((string) ($movement['tipo'] ?? '') === TripCashMovement::RETIRO) {
                    $advances += (float) ($movement['importe_ars'] ?? 0);
                }
            }
            $advances = round($advances, 2);
            $cash = round((float) ($detail['totals']['cash_balance_ars'] ?? 0) - $advances, 2);

            $payment = new TripSettlementPayment(
                $driverId,
                $command->paidAt ?? new DateTimeImmutable('today'),
                (float) ($settlement['commission_ars'] ?? 0),
                (float) ($settlement['other_earnings_ars'] ?? 0),
                (float) ($settlement['driver_expenses_ars'] ?? 0),
                $advances,
                $cash,
                $command->paymentMethodId,
                $command->receipt,
                $command->notes,
            );

            $expected = round((float) ($settlement['total_ars'] ?? 0), 2);
            if (abs($payment->total() - $expected) > 0.01) {
                throw new DomainException('No se pudo conciliar la liquidación del chofer con el saldo calculado.');
            }

            return $this->payments->add($trip->id() ?? 0, $companyId, $trip->branchId(), $payment, $actor->userId());
        });
    }

    private function company(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission(self::PERMISSION)) {
            throw new DomainException('No tenés permiso para marcar el pago de la liquidación del chofer.');
        }

        return $companyId;
    }
}
