<?php

declare(strict_types=1);

use App\Application\Assets\Port\EquipmentRepository;
use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\Port\ReadingPreventiveUnitOfWork;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\Measurement\Port\LaterReadingLookup;
use App\Application\Measurement\Port\ReadingRepository;
use App\Application\Measurement\Port\UnitOfWork;
use App\Application\Measurement\RegisterReadingHandler;
use App\Application\PreventiveMaintenance\EquipmentForPlan;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository;
use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Application\ReadingControl\AcceptTelemetryReading;
use App\Application\ReadingControl\Port\TelemetryReadingLookup;
use App\Application\ReadingControl\TelemetryReadingSnapshot;
use App\Application\ReadingControl\TelemetryReadingTarget;
use App\Domain\Assets\Equipment;
use App\Domain\Assets\EquipmentType;
use App\Domain\Measurement\EquipmentReading;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Domain\PreventiveMaintenance\UsoActual;
use PHPUnit\Framework\TestCase;

final class AcceptTelemetryReadingTest extends TestCase
{
    private function actor(array $permissions = ['lecturas.cargar'], array $branches = [7], bool $allBranches = false): ActorContext
    {
        return new ActorContext(9, 5, false, $allBranches, ['Operador'], $permissions, $branches);
    }

    private function target(
        ?int $currentKm = 120000,
        ?DateTimeImmutable $lastReadingAt = null,
        ?int $telemetryKm = 123000,
        ?DateTimeImmutable $observedAt = null,
        bool $absent = false,
        int $branchId = 7,
    ): TelemetryReadingTarget {
        return new TelemetryReadingTarget(
            equipmentId: 10,
            branchId: $branchId,
            equipmentCode: 'CAM-01',
            currentKm: $currentKm,
            lastReadingAt: $lastReadingAt ?? new DateTimeImmutable('2026-12-01 08:00:00'),
            snapshot: new TelemetryReadingSnapshot(
                equipmentId: 10,
                integrationId: 3,
                kilometers: $telemetryKm,
                observedAt: $observedAt ?? new DateTimeImmutable('2026-12-14 08:00:00'),
                provider: 'wialon',
                externalUnitId: '12345',
                absent: $absent,
            ),
        );
    }

    /** @return array{0: AcceptTelemetryReading, 1: TelemetryLookupFake5, 2: TelemetryEquipmentRepositoryFake5, 3: TelemetryReadingRepositoryFake5, 4: TelemetryOuterUnitOfWorkFake5} */
    private function build(?TelemetryReadingTarget $target): array
    {
        $equipment = Equipment::reconstitute(
            10, 5, 7, new EquipmentType(3, 'Camión', true, false), 'CAM-01', null,
            Equipment::ACTIVE, new DateTimeImmutable('2026-08-01'), null, null,
            $target?->currentKm, null,
        );
        $equipmentRepository = new TelemetryEquipmentRepositoryFake5($equipment);
        $readings = new TelemetryReadingRepositoryFake5();
        $innerUnitOfWork = new TelemetryInnerUnitOfWorkFake5();
        $outerUnitOfWork = new TelemetryOuterUnitOfWorkFake5();
        $register = new RegisterReadingHandler(
            $equipmentRepository,
            $readings,
            $innerUnitOfWork,
            new TelemetryLaterReadingLookupFake5(),
        );
        $reevaluate = new ReevaluateEquipmentAfterReading(
            new TelemetryPlanRepositoryFake5(),
            new TelemetryPreventiveAssetsFake5(new UsoActual($target?->currentKm, null)),
            new TelemetryPreventiveClockFake5(),
            new EvaluadorVencimiento(),
            new MaterializarAvisoVencido(new TelemetryNoticeRepositoryFake5()),
        );
        $coordinator = new RegisterReadingAndReevaluate(
            $register,
            $reevaluate,
            $outerUnitOfWork,
            new TelemetryMeasurementClockFake5(),
        );
        $lookup = new TelemetryLookupFake5($target);

        return [new AcceptTelemetryReading($lookup, $coordinator), $lookup, $equipmentRepository, $readings, $outerUnitOfWork];
    }

    public function testCreaLecturaTelemetriaYActualizaOdometroEnUnaTransaccion(): void
    {
        [$useCase, $lookup, $equipmentRepository, $readings, $unitOfWork] = $this->build($this->target());

        $result = $useCase->execute($this->actor(), 10);

        self::assertSame(123000, $result->currentKilometers);
        self::assertSame(1, $readings->appended?->origin() === EquipmentReading::TELEMETRY ? 1 : 0);
        self::assertSame(123000, $readings->appended?->measurement()->kilometers());
        self::assertSame('2026-12-14 08:00:00', $readings->appended?->recordedAt()->format('Y-m-d H:i:s'));
        self::assertSame(9, $readings->appended?->userId());
        self::assertSame('TELEMETRIA:wialon#12345@2026-12-14 08:00:00', $readings->appended?->originReference());
        self::assertStringContainsString('aceptada manualmente desde telemetría', (string) $readings->appended?->notes());
        self::assertSame(1, $equipmentRepository->updates);
        self::assertSame(1, $unitOfWork->commits);
        self::assertSame(0, $unitOfWork->rollbacks);
        self::assertSame([5, 10], $lookup->targetQuery);
    }

    public function testRechazaTelemetriaMenorSinPersistir(): void
    {
        [$useCase, , $equipmentRepository, $readings, $unitOfWork] = $this->build(
            $this->target(currentKm: 8812843, telemetryKm: 878851),
        );

        try {
            $useCase->execute($this->actor(), 10);
            self::fail('La telemetría menor debió rechazarse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('menos kilómetros', $exception->getMessage());
            self::assertNull($readings->appended);
            self::assertSame(0, $equipmentRepository->updates);
            self::assertSame(0, $unitOfWork->commits);
        }
    }

    public function testRechazaSaltoImplausibleSinPersistir(): void
    {
        [$useCase, , , $readings] = $this->build(
            $this->target(currentKm: 881135, telemetryKm: 8811354),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('salto de kilometraje imposible');

        try {
            $useCase->execute($this->actor(), 10);
        } finally {
            self::assertNull($readings->appended);
        }
    }

    public function testRechazaSinPermiso(): void
    {
        [$useCase, $lookup, , $readings] = $this->build($this->target());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No tenés permiso');

        try {
            $useCase->execute($this->actor(permissions: []), 10);
        } finally {
            self::assertSame([], $lookup->targetQuery);
            self::assertNull($readings->appended);
        }
    }

    public function testRechazaSucursalNoAutorizada(): void
    {
        [$useCase, , , $readings] = $this->build($this->target(branchId: 8));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No tenés acceso a la sucursal');

        try {
            $useCase->execute($this->actor(branches: [7]), 10);
        } finally {
            self::assertNull($readings->appended);
        }
    }

    public function testRechazaEquipoInexistenteOSinTelemetria(): void
    {
        [$withoutTarget] = $this->build(null);
        try {
            $withoutTarget->execute($this->actor(), 10);
            self::fail('Debió rechazar equipo inexistente.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no existe', $exception->getMessage());
        }

        $target = $this->target();
        $withoutSnapshot = new TelemetryReadingTarget(
            $target->equipmentId,
            $target->branchId,
            $target->equipmentCode,
            $target->currentKm,
            $target->lastReadingAt,
            null,
        );
        [$withoutTelemetry, , , $readings] = $this->build($withoutSnapshot);
        try {
            $withoutTelemetry->execute($this->actor(), 10);
            self::fail('Debió rechazar equipo sin telemetría.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no tiene datos de telemetría', $exception->getMessage());
            self::assertNull($readings->appended);
        }
    }

    public function testRechazaSegundaAceptacionDeLaMismaInstantanea(): void
    {
        [$useCase, , , $readings] = $this->build($this->target(currentKm: 123000, telemetryKm: 123000));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('coincide con la última lectura');

        try {
            $useCase->execute($this->actor(), 10);
        } finally {
            self::assertNull($readings->appended);
        }
    }
}

final class TelemetryLookupFake5 implements TelemetryReadingLookup
{
    public array $targetQuery = [];

    public function __construct(private ?TelemetryReadingTarget $target)
    {
    }

    public function snapshotsFor(int $companyId, array $equipmentIds): array
    {
        return [];
    }

    public function target(int $companyId, int $equipmentId): ?TelemetryReadingTarget
    {
        $this->targetQuery = [$companyId, $equipmentId];

        return $this->target;
    }
}

final class TelemetryEquipmentRepositoryFake5 implements EquipmentRepository
{
    public int $updates = 0;

    public function __construct(private ?Equipment $equipment)
    {
    }

    public function codeExists(int $companyId, string $code): bool { return false; }
    public function add(Equipment $equipment, int $actorUserId): int { return 1; }

    public function findForUpdate(int $equipmentId, int $companyId): ?Equipment
    {
        return $this->equipment?->id() === $equipmentId && $this->equipment->companyId() === $companyId
            ? $this->equipment
            : null;
    }

    public function updateCurrentUsage(Equipment $equipment, int $actorUserId): void
    {
        $this->updates++;
    }
}

final class TelemetryReadingRepositoryFake5 implements ReadingRepository
{
    public ?EquipmentReading $appended = null;

    public function append(EquipmentReading $reading): int
    {
        $this->appended = $reading;

        return 73;
    }
}

final class TelemetryInnerUnitOfWorkFake5 implements UnitOfWork
{
    public int $commits = 0;
    public int $rollbacks = 0;

    public function transactional(callable $operation): mixed
    {
        try {
            $result = $operation();
            $this->commits++;

            return $result;
        } catch (Throwable $exception) {
            $this->rollbacks++;
            throw $exception;
        }
    }
}

final class TelemetryOuterUnitOfWorkFake5 implements ReadingPreventiveUnitOfWork
{
    public int $commits = 0;
    public int $rollbacks = 0;

    public function transactional(callable $operation): mixed
    {
        try {
            $result = $operation();
            $this->commits++;

            return $result;
        } catch (Throwable $exception) {
            $this->rollbacks++;
            throw $exception;
        }
    }
}

final class TelemetryLaterReadingLookupFake5 implements LaterReadingLookup
{
    public function hasLaterReadingAtOrAbove(int $companyId, int $equipmentId, DateTimeImmutable $after, int $kilometers): bool
    {
        return false;
    }
}

final class TelemetryPlanRepositoryFake5 implements PlanMantenimientoRepository
{
    public function findScoped(int $companyId, int $planId, ?array $branchIds, bool $forUpdate = false): ?PlanMantenimiento { return null; }
    public function existsActive(int $companyId, int $equipmentId, int $serviceTypeId, ?array $branchIds): bool { return false; }
    public function listActiveScoped(int $companyId, ?array $branchIds): array { return []; }
    public function save(PlanMantenimiento $plan, int $actorUserId): int { return 1; }
}

final class TelemetryPreventiveAssetsFake5 implements PreventiveAssetGateway
{
    public function __construct(private UsoActual $usage) {}

    public function findScoped(int $companyId, int $equipmentId, ?array $branchIds): ?EquipmentForPlan
    {
        return new EquipmentForPlan($equipmentId, $companyId, 7, true, true, false, $this->usage);
    }
}

final class TelemetryPreventiveClockFake5 implements \App\Application\PreventiveMaintenance\Port\Clock
{
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-12-14 10:00:00'); }
}

final class TelemetryMeasurementClockFake5 implements \App\Application\Measurement\Port\Clock
{
    public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-12-14 10:00:00'); }
}

final class TelemetryNoticeRepositoryFake5 implements MaintenanceNoticeRepository
{
    public function findByCycleKey(int $companyId, int $planId, string $cycleKey): ?\App\Domain\PreventiveMaintenance\AvisoPlan { return null; }
    public function findScoped(int $companyId, int $noticeId, ?array $branchIds, bool $forUpdate = false): ?\App\Domain\PreventiveMaintenance\AvisoPlan { return null; }
    public function pendingForCycle(int $companyId, int $planId, string $claveCiclo): array { return []; }
    public function save(\App\Domain\PreventiveMaintenance\AvisoPlan $notice, ?int $actorUserId): int { return 1; }
}
