<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Audit\AuditAction;
use App\Application\Audit\Port\AuditTrail;
use App\Application\CustomerAccounts\Port\CustomerAccountsClock;
use App\Application\CustomerAccounts\Port\CustomerAccountsUnitOfWork;
use App\Application\CustomerAccounts\Port\LegForecastRepository;
use App\Application\Identity\ActorContext;
use DomainException;

/**
 * Excepción por viaje a la deuda prevista (#589): con motivo, el viaje deja de
 * prever deuda hasta que se formalice o se levante la excepción. La autoriza
 * quien puede formalizar cobros. No toca lo ya formalizado.
 */
final class ExceptTripFromForecast
{
    public function __construct(
        private readonly LegForecastRepository $forecasts,
        private readonly LegForecastReconciler $reconciler,
        private readonly CustomerAccountsUnitOfWork $unitOfWork,
        private readonly CustomerAccountsClock $clock,
        private readonly AuditTrail $audit,
    ) {
    }

    public function except(ActorContext $actor, int $tripId, string $reason): void
    {
        $companyId = CustomerAccountAccess::formalize($actor);
        $branchIds = CustomerAccountAccess::branches($actor);
        $reason = self::reason($reason, 'Explicá por qué el viaje no prevé deuda.');

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $reason): void {
            $branchId = $this->trip($companyId, $branchIds, $tripId);
            if ($this->forecasts->hasActiveException($companyId, $tripId)) {
                throw new DomainException('El viaje ya está exceptuado de la deuda prevista.');
            }
            $id = $this->forecasts->addException($companyId, $branchId, $tripId, $reason, $actor->userId(), $this->clock->now());
            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, $branchId, AuditAction::CLIENTE_CC_PREVISTO_EXCEPTUADO, 'viajes_operativos', $tripId,
                null, ['excepcion_id' => $id, 'estado' => 'EXCEPTUADO'], $reason,
            );
            $this->reconciler->reconcileTrip($actor, $companyId, $tripId);
        });
    }

    public function lift(ActorContext $actor, int $tripId, string $reason): void
    {
        $companyId = CustomerAccountAccess::formalize($actor);
        $branchIds = CustomerAccountAccess::branches($actor);
        $reason = self::reason($reason, 'Explicá por qué el viaje vuelve a prever deuda.');

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $branchIds, $tripId, $reason): void {
            $branchId = $this->trip($companyId, $branchIds, $tripId);
            if (! $this->forecasts->liftException($companyId, $tripId, $reason, $actor->userId(), $this->clock->now())) {
                throw new DomainException('El viaje no está exceptuado de la deuda prevista.');
            }
            CustomerAccountAudit::record(
                $this->audit, $actor, $companyId, $branchId, AuditAction::CLIENTE_CC_PREVISTO_EXCEPCION_LEVANTADA, 'viajes_operativos', $tripId,
                ['estado' => 'EXCEPTUADO'], ['estado' => 'PREVE_DEUDA'], $reason,
            );
            $this->reconciler->reconcileTrip($actor, $companyId, $tripId);
        });
    }

    /** @param list<int>|null $branchIds */
    private function trip(int $companyId, ?array $branchIds, int $tripId): int
    {
        $branchId = $this->forecasts->tripBranchForUpdate($companyId, $branchIds, $tripId);
        if ($branchId === null) {
            throw new DomainException('El viaje solicitado no existe o no está autorizado.');
        }

        return $branchId;
    }

    private static function reason(string $reason, string $missing): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new DomainException($missing);
        }
        if (mb_strlen($reason) > 500) {
            throw new DomainException('El motivo admite hasta 500 caracteres.');
        }

        return $reason;
    }
}
