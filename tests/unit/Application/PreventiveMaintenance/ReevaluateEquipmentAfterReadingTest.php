<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\PreventiveMaintenance\EquipmentForPlan;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\Port\Clock;
use App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository;
use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Domain\PreventiveMaintenance\AvisoPlan;
use App\Domain\PreventiveMaintenance\EstadoGestionAviso;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Domain\PreventiveMaintenance\UsoActual;
use PHPUnit\Framework\TestCase;

final class ReevaluateEquipmentAfterReadingTest extends TestCase
{
    public function testCorrectionThatMakesPlanOverdueMaterializesNoticeInCurrentCycle(): void
    {
        $plan = $this->kilometrePlan(baseKm: 90_000);
        $notices = new ReevaluateNoticeRepository();
        $useCase = $this->useCase([$plan], new UsoActual(105_000, null), $notices);

        $result = $useCase->execute($this->actor(), 20, 82);

        self::assertSame(1, $result['evaluated']);
        self::assertSame(1, $result['overdue']);
        self::assertCount(1, $result['notices']);
        self::assertCount(1, $notices->saved);
        $notice = $notices->saved[0];
        self::assertSame(EstadoGestionAviso::PENDIENTE, $notice->estadoGestion());
        self::assertSame(AvisoPlan::claveCicloPara($plan), $notice->claveCiclo());
    }

    public function testCorrectionThatLeavesPlanUpToDateResolvesOnlyPendingNoticeOfCurrentCycle(): void
    {
        $plan = $this->kilometrePlan(baseKm: 90_000);
        $currentKey = AvisoPlan::claveCicloPara($plan);
        $detectedAt = new DateTimeImmutable('2026-12-01 08:00:00');

        $pendingCurrent = AvisoPlan::reconstituir(
            501, 5, 12, 20, $currentKey, ['KILOMETRAJE'], $detectedAt,
            EstadoGestionAviso::PENDIENTE, null, null,
        );

        $olderPlan = $this->kilometrePlan(baseKm: 80_000);
        $otherCycle = AvisoPlan::reconstituir(
            502, 5, 12, 20, AvisoPlan::claveCicloPara($olderPlan), ['KILOMETRAJE'], $detectedAt,
            EstadoGestionAviso::PENDIENTE, null, null,
        );
        $otherPlan = $this->kilometrePlan(id: 13, baseKm: 90_000);
        $otherPlanNotice = AvisoPlan::reconstituir(
            503, 5, 13, 20, AvisoPlan::claveCicloPara($otherPlan), ['KILOMETRAJE'], $detectedAt,
            EstadoGestionAviso::PENDIENTE, null, null,
        );
        $converted = AvisoPlan::reconstituir(
            504, 5, 12, 20, AvisoPlan::claveCicloPara($olderPlan), ['KILOMETRAJE'], $detectedAt,
            EstadoGestionAviso::CONVERTIDO, new DateTimeImmutable('2026-12-02 09:00:00'), null,
        );
        $resolved = AvisoPlan::reconstituir(
            505, 5, 12, 20, AvisoPlan::claveCicloPara($olderPlan), ['KILOMETRAJE'], $detectedAt,
            EstadoGestionAviso::RESUELTO, new DateTimeImmutable('2026-12-03 09:00:00'), 'Motivo previo',
        );

        $notices = new ReevaluateNoticeRepository([
            $pendingCurrent, $otherCycle, $otherPlanNotice, $converted, $resolved,
        ]);
        $useCase = $this->useCase([$plan], new UsoActual(95_000, null), $notices, now: '2026-12-15 10:30:00');

        $result = $useCase->execute($this->actor(), 20, 82);

        self::assertSame(1, $result['evaluated']);
        self::assertSame(0, $result['overdue']);
        self::assertSame([501], $result['resolved']);
        self::assertSame(EstadoGestionAviso::RESUELTO, $pendingCurrent->estadoGestion());
        self::assertSame('2026-12-15 10:30:00', $pendingCurrent->fechaResolucion()?->format('Y-m-d H:i:s'));
        $reason = (string) $pendingCurrent->motivoResolucion();
        self::assertStringContainsString('Lectura corregida #82', $reason);
        self::assertStringContainsString('Objetivo vigente del plan', $reason);
        self::assertStringContainsString('100.000', $reason);

        self::assertSame(EstadoGestionAviso::PENDIENTE, $otherCycle->estadoGestion());
        self::assertSame(EstadoGestionAviso::PENDIENTE, $otherPlanNotice->estadoGestion());
        self::assertSame(EstadoGestionAviso::CONVERTIDO, $converted->estadoGestion());
        self::assertNull($converted->motivoResolucion());
        self::assertSame(EstadoGestionAviso::RESUELTO, $resolved->estadoGestion());
        self::assertSame('Motivo previo', $resolved->motivoResolucion());
        self::assertCount(1, $notices->saved);
    }

    public function testNormalReadingDoesNotResolvePendingNotices(): void
    {
        $plan = $this->kilometrePlan(baseKm: 90_000);
        $pending = AvisoPlan::reconstituir(
            501, 5, 12, 20, AvisoPlan::claveCicloPara($plan), ['KILOMETRAJE'],
            new DateTimeImmutable('2026-12-01 08:00:00'),
            EstadoGestionAviso::PENDIENTE, null, null,
        );
        $notices = new ReevaluateNoticeRepository([$pending]);
        $useCase = $this->useCase([$plan], new UsoActual(95_000, null), $notices);

        $result = $useCase->execute($this->actor(), 20);

        self::assertSame([], $result['resolved']);
        self::assertCount(0, $notices->saved);
        self::assertSame(EstadoGestionAviso::PENDIENTE, $pending->estadoGestion());
    }

    public function testEquipmentWithoutActivePlansDoesNotFail(): void
    {
        $notices = new ReevaluateNoticeRepository();
        $useCase = $this->useCase([], new UsoActual(100, null), $notices);

        $result = $useCase->execute($this->actor(), 20, 82);

        self::assertSame(0, $result['evaluated']);
        self::assertSame(0, $result['overdue']);
        self::assertSame([], $result['notices']);
        self::assertSame([], $result['resolved']);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(9, 5, false, false, ['Responsable'], ['lecturas.corregir'], [7]);
    }

    /** @param list<PlanMantenimiento> $plans */
    private function useCase(
        array $plans,
        UsoActual $usage,
        MaintenanceNoticeRepository $notices,
        string $now = '2026-12-15 09:00:00',
    ): ReevaluateEquipmentAfterReading {
        return new ReevaluateEquipmentAfterReading(
            new ReevaluatePlanRepository($plans),
            new ReevaluateAssetGateway(new EquipmentForPlan(20, 5, 7, true, true, true, $usage)),
            new ReevaluateClock(new DateTimeImmutable($now)),
            new EvaluadorVencimiento(),
            new MaterializarAvisoVencido($notices),
            $notices,
        );
    }

    private function kilometrePlan(int $id = 12, int $baseKm = 90_000): PlanMantenimiento
    {
        return PlanMantenimiento::reconstituir(
            $id, 5, 20, 3,
            10_000, null, null,
            1_000, null, null,
            $baseKm, null, null,
            $baseKm + 10_000, null, null,
            'MEDIA', true, null,
        );
    }
}

final class ReevaluatePlanRepository implements PlanMantenimientoRepository
{
    /** @param list<PlanMantenimiento> $plans */
    public function __construct(private readonly array $plans)
    {
    }

    public function findScoped(int $companyId, int $planId, ?array $branchIds, bool $forUpdate = false): ?PlanMantenimiento
    {
        foreach ($this->plans as $plan) {
            if ($plan->id() === $planId) {
                return $plan;
            }
        }

        return null;
    }

    public function existsActive(int $companyId, int $equipmentId, int $serviceTypeId, ?array $branchIds): bool
    {
        return false;
    }

    public function listActiveScoped(int $companyId, ?array $branchIds): array
    {
        return $this->plans;
    }

    public function save(PlanMantenimiento $plan, int $actorUserId): int
    {
        return (int) $plan->id();
    }
}

final readonly class ReevaluateAssetGateway implements PreventiveAssetGateway
{
    public function __construct(private EquipmentForPlan $equipment)
    {
    }

    public function findScoped(int $companyId, int $equipmentId, ?array $branchIds): ?EquipmentForPlan
    {
        return $this->equipment;
    }
}

final readonly class ReevaluateClock implements Clock
{
    public function __construct(private DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class ReevaluateNoticeRepository implements MaintenanceNoticeRepository
{
    /** @var list<AvisoPlan> */
    private array $notices;

    /** @var list<AvisoPlan> */
    public array $saved = [];

    private int $nextId = 900;

    /** @param list<AvisoPlan> $notices */
    public function __construct(array $notices = [])
    {
        $this->notices = $notices;
    }

    public function findByCycleKey(int $companyId, int $planId, string $cycleKey): ?AvisoPlan
    {
        foreach ($this->notices as $notice) {
            if ($notice->empresaId() === $companyId
                && $notice->planId() === $planId
                && $notice->claveCiclo() === $cycleKey) {
                return $notice;
            }
        }

        return null;
    }

    public function findScoped(int $companyId, int $noticeId, ?array $branchIds, bool $forUpdate = false): ?AvisoPlan
    {
        foreach ($this->notices as $notice) {
            if ($notice->empresaId() === $companyId && $notice->id() === $noticeId) {
                return $notice;
            }
        }

        return null;
    }

    public function pendingForCycle(int $companyId, int $planId, string $claveCiclo): array
    {
        return array_values(array_filter(
            $this->notices,
            static fn (AvisoPlan $notice): bool => $notice->empresaId() === $companyId
                && $notice->planId() === $planId
                && $notice->claveCiclo() === $claveCiclo
                && $notice->estadoGestion() === EstadoGestionAviso::PENDIENTE,
        ));
    }

    public function save(AvisoPlan $notice, ?int $actorUserId): int
    {
        if ($notice->id() === null) {
            $id = $this->nextId++;
            $notice = AvisoPlan::reconstituir(
                $id,
                $notice->empresaId(),
                $notice->planId(),
                $notice->equipoId(),
                $notice->claveCiclo(),
                $notice->criteriosDisparadores(),
                $notice->fechaDeteccion(),
                $notice->estadoGestion(),
                $notice->fechaResolucion(),
                $notice->motivoResolucion(),
            );
            $this->notices[] = $notice;
            $this->saved[] = $notice;

            return $id;
        }

        foreach ($this->notices as $index => $existing) {
            if ($existing->id() === $notice->id() && $existing->empresaId() === $notice->empresaId()) {
                $this->notices[$index] = $notice;
                break;
            }
        }
        $this->saved[] = $notice;

        return (int) $notice->id();
    }
}
