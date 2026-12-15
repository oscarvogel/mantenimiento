<?php

declare(strict_types=1);

namespace App\Application\PreventiveMaintenance;

use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use DateTimeImmutable;

/**
 * Recalcula la base y el proximo objetivo de un plan cuando se corrige la
 * lectura de salida de la OT finalizada que lo cerro.
 *
 * La guardia evita pisar un ciclo posterior: solo recalcula si la base actual
 * del plan sigue siendo la que dejo esa OT (o no hay una base posterior).
 */
final readonly class RecalcularPlanTrasCorreccionOt
{
    public function __construct(
        private PlanMantenimientoRepository $plans,
        private RecalcularPlanTrasCierre $recalculate,
    ) {
    }

    public function execute(
        int $companyId,
        int $planId,
        ?array $branchIds,
        DateTimeImmutable $completedAt,
        ?int $oldKilometers,
        ?int $oldHoursTenths,
        ?int $newKilometers,
        ?int $newHoursTenths,
        int $actorUserId,
    ): bool {
        $plan = $this->plans->findScoped($companyId, $planId, $branchIds, true);
        if ($plan === null || ! $plan->activo()) {
            return false;
        }

        if ($plan->usaKilometraje()) {
            if ($newKilometers === null || ! $this->hasNoLaterBase($plan->baseKm(), $oldKilometers)) {
                return false;
            }
        }

        if ($plan->usaHorometro()) {
            if ($newHoursTenths === null || ! $this->hasNoLaterBase($plan->baseHorasDecimas(), $oldHoursTenths)) {
                return false;
            }
        }

        if ($plan->usaFecha()) {
            $currentDate = $plan->baseFecha()?->format('Y-m-d');
            if ($currentDate !== null && $currentDate > $completedAt->format('Y-m-d')) {
                return false;
            }
        }

        $this->recalculate->execute(
            $companyId,
            $planId,
            $branchIds,
            $completedAt,
            $newKilometers,
            $newHoursTenths,
            $actorUserId,
        );

        return true;
    }

    private function hasNoLaterBase(?int $currentBase, ?int $previousOtValue): bool
    {
        if ($currentBase === null) {
            return true;
        }
        if ($previousOtValue === null) {
            return false;
        }

        return $currentBase <= $previousOtValue;
    }
}
