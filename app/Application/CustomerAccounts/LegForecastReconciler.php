<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts;

use App\Application\Audit\AuditAction;
use App\Application\Audit\Port\AuditTrail;
use App\Application\CustomerAccounts\Port\BillableLegLookup;
use App\Application\CustomerAccounts\Port\CustomerAccountRepository;
use App\Application\CustomerAccounts\Port\CustomerAccountsClock;
use App\Application\CustomerAccounts\Port\CustomerAccountsUnitOfWork;
use App\Application\CustomerAccounts\Port\LegForecastRepository;
use App\Application\Identity\ActorContext;
use App\Domain\CustomerAccounts\CustomerCharge;
use App\Domain\CustomerAccounts\ForecastChange;
use App\Domain\CustomerAccounts\ForecastEligibility;
use App\Domain\CustomerAccounts\LegForecast;
use App\Domain\CustomerAccounts\Money;

/**
 * Mantiene la deuda prevista de un tramo al día con el viaje (#589).
 *
 * No recibe qué cambió: vuelve a leer el tramo y decide. Así crear, editar,
 * anular el tramo, cancelar el viaje, formalizar, anular el cargo o cerrar como
 * no cobrable pasan todos por la misma regla, y repetir la llamada no duplica
 * nada. Corre dentro de la transacción de quien lo llama (Viajes o la propia
 * cuenta corriente): si algo falla, se revierte junto con el cambio del viaje.
 *
 * No valida permisos de la cuenta corriente: es la consecuencia de una
 * operación que ya se autorizó (el operador de viajes que carga un flete no
 * necesita poder formalizar). La empresa la fija quien llama.
 */
final class LegForecastReconciler
{
    public function __construct(
        private readonly BillableLegLookup $legs,
        private readonly CustomerAccountRepository $accounts,
        private readonly LegForecastRepository $forecasts,
        private readonly CustomerAccountsUnitOfWork $unitOfWork,
        private readonly CustomerAccountsClock $clock,
        private readonly AuditTrail $audit,
    ) {
    }

    public function reconcileLeg(ActorContext $actor, int $companyId, int $legId): ForecastChange
    {
        return $this->unitOfWork->transactional(function () use ($actor, $companyId, $legId): ForecastChange {
            $leg = $this->legs->findForUpdate($companyId, null, $legId);
            $key = LegForecast::keyFor($legId);
            $eligibility = ForecastEligibility::evaluate(
                $leg,
                $leg !== null && $this->accounts->hasActiveCharge($companyId, $key),
                $leg !== null && $this->accounts->hasActiveNonCollectible($companyId, $key),
                $leg !== null && $this->forecasts->hasActiveException($companyId, $leg->tripId()),
            );
            $active = $this->forecasts->findActiveForUpdate($companyId, $legId);
            $current = $active['forecast'] ?? null;
            $change = $eligibility->changeFrom($current);
            $desired = $eligibility->forecast();
            $now = $this->clock->now();

            switch ($change) {
                case ForecastChange::CREATE:
                    $id = $this->forecasts->add($companyId, $desired, null, $actor->userId(), $now);
                    $this->record($actor, $companyId, $desired->branchId(), AuditAction::CLIENTE_CC_PREVISTO_RECONOCIDO, $id, null, $desired->snapshot());
                    break;
                case ForecastChange::REPLACE:
                    $this->forecasts->close($companyId, $active['id'], LegForecastRepository::REEMPLAZADO, 'MODIFICADO', null, $actor->userId(), $now);
                    $id = $this->forecasts->add($companyId, $desired, $active['id'], $actor->userId(), $now);
                    $this->record($actor, $companyId, $desired->branchId(), AuditAction::CLIENTE_CC_PREVISTO_MODIFICADO, $id, $current->snapshot(), $desired->snapshot() + ['reemplaza_id' => $active['id']]);
                    break;
                case ForecastChange::CANCEL:
                    $reason = (string) $eligibility->reason();
                    // Formalizar lo cierra `markFormalized`, que guarda el cargo definitivo.
                    $status = $reason === ForecastEligibility::FORMALIZADO ? LegForecastRepository::FORMALIZADO : LegForecastRepository::CANCELADO;
                    $this->forecasts->close($companyId, $active['id'], $status, $reason, null, $actor->userId(), $now);
                    $this->record(
                        $actor, $companyId, $current->branchId(), AuditAction::CLIENTE_CC_PREVISTO_CANCELADO, $active['id'],
                        $current->snapshot(), ['estado' => $status, 'motivo' => $reason], ForecastEligibility::LABELS[$reason] ?? $reason,
                    );
                    break;
                case ForecastChange::KEEP:
                case ForecastChange::NONE:
                    break;
            }

            return $change;
        });
    }

    public function reconcileTrip(ActorContext $actor, int $companyId, int $tripId): void
    {
        $this->unitOfWork->transactional(function () use ($actor, $companyId, $tripId): void {
            foreach ($this->forecasts->legIdsOfTrip($companyId, $tripId) as $legId) {
                $this->reconcileLeg($actor, $companyId, $legId);
            }
        });
    }

    /**
     * El tramo se formalizó: el previsto no se duplica, pasa a `FORMALIZADO` y
     * apunta al cargo definitivo. La diferencia entre lo previsto y lo
     * formalizado queda en la auditoría. Un tramo sin previsto (cargado antes
     * de #589) se formaliza igual.
     */
    public function markFormalized(ActorContext $actor, int $companyId, CustomerCharge $charge, int $chargeId): void
    {
        $leg = $charge->leg();
        if ($leg === null) {
            return;
        }

        $this->unitOfWork->transactional(function () use ($actor, $companyId, $charge, $chargeId, $leg): void {
            $active = $this->forecasts->findActiveForUpdate($companyId, $leg->legId());
            if ($active === null) {
                return;
            }
            $forecast = $active['forecast'];
            $this->forecasts->close($companyId, $active['id'], LegForecastRepository::FORMALIZADO, ForecastEligibility::FORMALIZADO, $chargeId, $actor->userId(), $this->clock->now());
            $this->record(
                $actor, $companyId, $leg->branchId(), AuditAction::CLIENTE_CC_PREVISTO_FORMALIZADO, $active['id'],
                $forecast->snapshot(),
                ['estado' => LegForecastRepository::FORMALIZADO, 'cargo_id' => $chargeId] + self::difference($forecast, $charge),
            );
        });
    }

    /** @return array<string,mixed> */
    private static function difference(LegForecast $forecast, CustomerCharge $charge): array
    {
        $chargeCurrency = $charge->rate()->currency();
        $chargeOriginal = Money::toMinor($charge->originalAmount());
        $chargeArs = Money::toMinor($charge->amountArs());

        return [
            'modalidad' => $charge->modality(),
            'moneda_definitiva' => $chargeCurrency,
            'importe_definitivo' => Money::format($chargeOriginal),
            'importe_ars_definitivo' => Money::format($chargeArs),
            'diferencia_original' => $chargeCurrency === $forecast->currency() ? Money::format($chargeOriginal - $forecast->amountMinor()) : null,
            'diferencia_ars' => $forecast->arsMinor() === null ? null : Money::format($chargeArs - $forecast->arsMinor()),
        ];
    }

    /**
     * @param array<string,mixed>|null $before
     * @param array<string,mixed>|null $after
     */
    private function record(ActorContext $actor, int $companyId, int $branchId, AuditAction $action, int $id, ?array $before, ?array $after, ?string $reason = null): void
    {
        CustomerAccountAudit::record($this->audit, $actor, $companyId, $branchId, $action, 'cliente_cc_previstos', $id, $before, $after, $reason);
    }
}
