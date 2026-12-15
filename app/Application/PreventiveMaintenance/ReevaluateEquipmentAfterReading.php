<?php

declare(strict_types=1);

namespace App\Application\PreventiveMaintenance;

use App\Application\Identity\ActorContext;
use App\Application\PreventiveMaintenance\Port\Clock;
use App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository;
use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway;
use App\Domain\PreventiveMaintenance\AvisoPlan;
use App\Domain\PreventiveMaintenance\EstadoPlan;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Domain\PreventiveMaintenance\UsoActual;
use DomainException;

final readonly class ReevaluateEquipmentAfterReading
{
    public function __construct(
        private PlanMantenimientoRepository $plans,
        private PreventiveAssetGateway $assets,
        private Clock $clock,
        private EvaluadorVencimiento $evaluator,
        private MaterializarAvisoVencido $materialize,
        private ?MaintenanceNoticeRepository $notices = null,
    ) {
    }

    /**
     * @param int|null $correctedReadingId Identidad de la lectura corregida cuando
     *        la reevaluacion se origina en una correccion. Si el plan deja de estar
     *        vencido, sus avisos PENDIENTE del ciclo actual se resuelven con motivo.
     * @return array{evaluated:int, overdue:int, notices:list<int>, resolved:list<int>}
     */
    public function execute(ActorContext $actor, int $equipmentId, ?int $correctedReadingId = null): array
    {
        if ($equipmentId <= 0 || $actor->isSuperAdmin() || $actor->companyId() === null) {
            throw new DomainException('La reevaluación requiere un equipo y actor de empresa válidos.');
        }

        $companyId = $actor->companyId();
        $branchIds = $actor->hasAllCompanyBranches() ? null : $actor->branchIds();
        $equipment = $this->assets->findScoped($companyId, $equipmentId, $branchIds);
        if ($equipment === null || ! $equipment->active) {
            throw new DomainException('El equipo leído no está disponible dentro del alcance autorizado.');
        }

        $evaluated = 0;
        $overdue = 0;
        $notices = [];
        $resolved = [];
        $now = $this->clock->now();
        foreach ($this->plans->listActiveScoped($companyId, $branchIds) as $plan) {
            if ($plan->equipoId() !== $equipmentId) {
                continue;
            }
            ++$evaluated;
            $evaluation = $this->evaluator->evaluar($plan, $equipment->currentUsage, $now);
            if ($evaluation->estado() !== EstadoPlan::VENCIDO) {
                if ($correctedReadingId !== null) {
                    $resolved = array_merge(
                        $resolved,
                        $this->resolvePendingNoticesForCurrentCycle(
                            $companyId,
                            $plan,
                            $equipment->currentUsage,
                            $correctedReadingId,
                            $now,
                            $actor->userId(),
                        ),
                    );
                }
                continue;
            }
            ++$overdue;
            $notices[] = $this->materialize->execute($plan, $evaluation, $now, $actor->userId());
        }

        return [
            'evaluated' => $evaluated,
            'overdue' => $overdue,
            'notices' => $notices,
            'resolved' => $resolved,
        ];
    }

    /** @return list<int> */
    private function resolvePendingNoticesForCurrentCycle(
        int $companyId,
        PlanMantenimiento $plan,
        UsoActual $usage,
        int $correctedReadingId,
        \DateTimeImmutable $at,
        int $actorUserId,
    ): array {
        if ($this->notices === null || $plan->id() === null) {
            return [];
        }

        $cycleKey = AvisoPlan::claveCicloPara($plan);
        $reason = $this->resolutionReason($plan, $usage, $correctedReadingId);
        $resolved = [];
        foreach ($this->notices->pendingForCycle($companyId, $plan->id(), $cycleKey) as $notice) {
            $notice->marcarResuelto($at, $reason);
            $this->notices->save($notice, $actorUserId);
            $resolved[] = (int) $notice->id();
        }

        return $resolved;
    }

    private function resolutionReason(PlanMantenimiento $plan, UsoActual $usage, int $correctedReadingId): string
    {
        $current = [];
        if ($usage->kilometraje() !== null) {
            $current[] = 'km ' . number_format($usage->kilometraje(), 0, ',', '.');
        }
        if ($usage->horasDecimas() !== null) {
            $current[] = 'horómetro ' . number_format($usage->horasDecimas() / 10, 1, ',', '.') . ' h';
        }

        $objective = [];
        if ($plan->usaKilometraje() && $plan->proximoKm() !== null) {
            $objective[] = 'km ' . number_format($plan->proximoKm(), 0, ',', '.');
        }
        if ($plan->usaHorometro() && $plan->proximasHorasDecimas() !== null) {
            $objective[] = 'horómetro ' . number_format($plan->proximasHorasDecimas() / 10, 1, ',', '.') . ' h';
        }
        if ($plan->usaFecha() && $plan->proximaFecha() !== null) {
            $objective[] = 'fecha ' . $plan->proximaFecha()->format('d/m/Y');
        }

        $reason = sprintf(
            'Lectura corregida #%d: el equipo ya no está vencido (uso actual %s). Objetivo vigente del plan: %s.',
            $correctedReadingId,
            $current === [] ? 'sin datos' : implode(', ', $current),
            $objective === [] ? 'sin objetivo definido' : implode(', ', $objective),
        );

        return mb_substr($reason, 0, 500);
    }
}
