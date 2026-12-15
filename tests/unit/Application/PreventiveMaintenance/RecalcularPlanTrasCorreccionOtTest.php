<?php

declare(strict_types=1);

use App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository;
use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use App\Application\PreventiveMaintenance\Port\ServiceTypeGateway;
use App\Application\PreventiveMaintenance\RecalcularPlanTrasCierre;
use App\Application\PreventiveMaintenance\RecalcularPlanTrasCorreccionOt;
use App\Domain\PreventiveMaintenance\AvisoPlan;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use PHPUnit\Framework\TestCase;

final class RecalcularPlanTrasCorreccionOtTest extends TestCase
{
    public function testRecalculatesPlanWhenCurrentBaseMatchesPreviousWorkOrderValue(): void
    {
        $plan = $this->plan(baseKm: 100_000);
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans);

        $updated = $useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30 12:00:00'),
            100_000, null, 95_000, null, 9,
        );

        self::assertTrue($updated);
        self::assertNotNull($plans->saved);
        self::assertSame(95_000, $plans->saved->baseKm());
        self::assertSame(105_000, $plans->saved->proximoKm());
    }

    public function testDoesNotOverwritePlanAlreadyClosedByLaterService(): void
    {
        $plan = $this->plan(baseKm: 120_000);
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans);

        $updated = $useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30 12:00:00'),
            100_000, null, 95_000, null, 9,
        );

        self::assertFalse($updated);
        self::assertNull($plans->saved);
        self::assertSame(120_000, $plan->baseKm());
    }

    public function testAppliesHoursGuardForLaterCycle(): void
    {
        $plan = $this->hoursPlan(baseHoursTenths: 1_200);
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans, hours: true);

        $updated = $useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30 12:00:00'),
            null, 1_000, null, 900, 9,
        );

        self::assertFalse($updated);
        self::assertNull($plans->saved);
    }

    public function testRecalculatesHoursPlanWhenBaseMatches(): void
    {
        $plan = $this->hoursPlan(baseHoursTenths: 1_000);
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans, hours: true);

        $updated = $useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30 12:00:00'),
            null, 1_000, null, 900, 9,
        );

        self::assertTrue($updated);
        self::assertSame(900, $plans->saved?->baseHorasDecimas());
        self::assertSame(1_000, $plans->saved?->proximasHorasDecimas());
    }

    public function testRecalculatesPlanWhenItHasNoCurrentBase(): void
    {
        $plan = PlanMantenimiento::reconstituir(
            12, 5, 20, 3,
            10_000, null, null,
            1_000, null, null,
            null, null, null,
            null, null, null,
            'MEDIA', true, null,
        );
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans);

        $updated = $useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30'),
            100_000, null, 95_000, null, 9,
        );

        self::assertTrue($updated);
        self::assertSame(95_000, $plans->saved?->baseKm());
    }

    public function testInactivePlanIsNotRecalculated(): void
    {
        $plan = PlanMantenimiento::reconstituir(
            12, 5, 20, 3,
            10_000, null, null,
            1_000, null, null,
            100_000, null, null,
            110_000, null, null,
            'MEDIA', false, null,
        );
        $plans = new CorrectionOtPlanRepository($plan);
        $useCase = $this->useCase($plans);

        self::assertFalse($useCase->execute(
            5, 12, null, new DateTimeImmutable('2026-11-30'),
            100_000, null, 95_000, null, 9,
        ));
        self::assertNull($plans->saved);
    }

    private function useCase(CorrectionOtPlanRepository $plans, bool $hours = false): RecalcularPlanTrasCorreccionOt
    {
        $recalculate = new RecalcularPlanTrasCierre(
            $plans,
            new CorrectionOtServiceGateway($hours),
            new CorrectionOtNoticeRepository(),
        );

        return new RecalcularPlanTrasCorreccionOt($plans, $recalculate);
    }

    private function plan(int $baseKm): PlanMantenimiento
    {
        return PlanMantenimiento::reconstituir(
            12, 5, 20, 3,
            10_000, null, null,
            1_000, null, null,
            $baseKm, null, null,
            $baseKm + 10_000, null, null,
            'MEDIA', true, null,
        );
    }

    private function hoursPlan(int $baseHoursTenths): PlanMantenimiento
    {
        return PlanMantenimiento::reconstituir(
            12, 5, 20, 3,
            null, 100, null,
            null, 10, null,
            null, $baseHoursTenths, null,
            null, $baseHoursTenths + 100, null,
            'MEDIA', true, null,
        );
    }
}

final class CorrectionOtPlanRepository implements PlanMantenimientoRepository
{
    public ?PlanMantenimiento $saved = null;

    public function __construct(private readonly ?PlanMantenimiento $found)
    {
    }

    public function findScoped(int $companyId, int $planId, ?array $branchIds, bool $forUpdate = false): ?PlanMantenimiento
    {
        return $this->found;
    }

    public function existsActive(int $companyId, int $equipmentId, int $serviceTypeId, ?array $branchIds): bool
    {
        return false;
    }

    public function listActiveScoped(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function save(PlanMantenimiento $plan, int $actorUserId): int
    {
        $this->saved = $plan;

        return (int) $plan->id();
    }
}

final readonly class CorrectionOtServiceGateway implements ServiceTypeGateway
{
    public function __construct(private bool $hours)
    {
    }

    public function findActiveDefinition(int $companyId, int $serviceTypeId): ?array
    {
        return [
            'id' => 3,
            'intervalKm' => $this->hours ? null : 10_000,
            'intervalHoursTenths' => $this->hours ? 100 : null,
            'intervalDays' => null,
            'warningKm' => $this->hours ? null : 1_000,
            'warningHoursTenths' => $this->hours ? 10 : null,
            'warningDays' => null,
            'priority' => 'MEDIA',
        ];
    }
}

final class CorrectionOtNoticeRepository implements MaintenanceNoticeRepository
{
    public function findByCycleKey(int $companyId, int $planId, string $cycleKey): ?AvisoPlan
    {
        return null;
    }

    public function findScoped(int $companyId, int $noticeId, ?array $branchIds, bool $forUpdate = false): ?AvisoPlan
    {
        return null;
    }

    public function pendingForCycle(int $companyId, int $planId, string $claveCiclo): array
    {
        return [];
    }

    public function save(AvisoPlan $notice, ?int $actorUserId): int
    {
        return 1;
    }
}
