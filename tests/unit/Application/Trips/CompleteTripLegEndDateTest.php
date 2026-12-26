<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Identity\ActorContext;
use App\Application\Trips\CompleteTripLegEndDate;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripLegCommercialData;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;

final class CompleteTripLegEndDateTest extends TestCase
{
    public function testCompletesTheMissingEndDateAndAuditsTheCorrection(): void
    {
        $trips = new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO);
        $legs = new CompleteEndDateLegRepositoryFake();
        $commercial = new CompleteEndDateCommercialLookupFake();
        $unitOfWork = new CompleteEndDateUnitOfWorkFake();
        $useCase = $this->useCase($trips, $legs, $commercial, null, $unitOfWork);

        $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-04 23:30:00'));

        self::assertSame(1, $unitOfWork->calls);
        self::assertSame([5, [10], 55], $trips->query);
        self::assertNotNull($legs->completed);
        self::assertSame([5, 10, 55, 9, '2026-11-04', 1, 'Carga de la fecha de fin faltante'], $legs->completed);
        self::assertSame(0, $legs->updates);
        self::assertSame(0, $legs->corrections);
        self::assertSame(0, $trips->saves);
        self::assertSame(0, $trips->plannedReturnUpdates);
    }

    public function testRequiresTheTripsOperationPermission(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        try {
            $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]), 55, 9, new DateTimeImmutable('2026-11-04'));
            self::fail('Sin viajes.operar no se puede cargar la fecha.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('permiso', $exception->getMessage());
        }
        self::assertNull($legs->completed);
    }

    public function testRejectsAnotherBranchScope(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no existe o no está autorizado');
        try {
            $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.operar'], [20]), 55, 9, new DateTimeImmutable('2026-11-04'));
        } finally {
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsAnOpenTrip(): void
    {
        foreach ([Trip::PLANIFICADO, Trip::EN_CURSO, Trip::CANCELADO] as $status) {
            $legs = new CompleteEndDateLegRepositoryFake();
            $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake($status), $legs);

            try {
                $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-04'));
                self::fail('Solo se completa la fecha en un viaje finalizado.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('viaje finalizado', $exception->getMessage());
            }
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsAnAnnulledLeg(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $legs->annulled = true;
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anulado');
        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-04'));
        } finally {
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsALegThatBelongsToAnotherTrip(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $legs->belongs = false;
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no pertenece a este viaje');
        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-04'));
        } finally {
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsALegLinkedToABillingComprobante(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs, null, $estados);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('vinculado a un comprobante de facturación');
        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-04'));
        } finally {
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsALegThatAlreadyHasEndDate(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $commercial = new CompleteEndDateCommercialLookupFake();
        $commercial->data->endDate = new DateTimeImmutable('2026-11-04');
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs, $commercial);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El tramo ya tiene fecha de fin. Para cambiarla usá «Corregir tramo».');
        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-05'));
        } finally {
            self::assertNull($legs->completed);
        }
    }

    public function testRejectsAnEndDateBeforeTheLegStart(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-01'));
            self::fail('La fecha de fin no puede ser anterior al inicio del tramo.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('anterior', $exception->getMessage());
            self::assertStringContainsString('02/11/2026', $exception->getMessage());
        }
        self::assertNull($legs->completed);
    }

    public function testUsesTheTripDepartureWhenTheLegHasNoStartDate(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $commercial = new CompleteEndDateCommercialLookupFake();
        $commercial->data->startDate = null;
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs, $commercial);

        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-10-31'));
            self::fail('La fecha de fin no puede ser anterior a la salida real.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('salida real del viaje', $exception->getMessage());
            self::assertStringContainsString('01/11/2026', $exception->getMessage());
        }
        self::assertNull($legs->completed);

        $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-01'));
        self::assertNotNull($legs->completed);
        self::assertSame('2026-11-01', $legs->completed[4]);
    }

    public function testRejectsAnEndDateAfterTheActualReturn(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        try {
            $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-06'));
            self::fail('La fecha de fin no puede ser posterior al regreso real.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('posterior', $exception->getMessage());
            self::assertStringContainsString('05/11/2026', $exception->getMessage());
        }
        self::assertNull($legs->completed);
    }

    public function testComparesOnlyDaysAndAllowsTheReturnDay(): void
    {
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-05 23:59:59'));

        self::assertSame('2026-11-05', $legs->completed[4]);
    }

    public function testWorksEvenWithPaidSettlementAndFormalizedCharge(): void
    {
        // La fecha de fin no mueve importes: no depende del pago ni del cargo.
        $legs = new CompleteEndDateLegRepositoryFake();
        $useCase = $this->useCase(new CompleteEndDateTripRepositoryFake(Trip::FINALIZADO), $legs);

        $useCase->execute($this->actor(), 55, 9, new DateTimeImmutable('2026-11-03'));

        self::assertNotNull($legs->completed);
        self::assertSame('2026-11-03', $legs->completed[4]);
    }

    private function useCase(
        CompleteEndDateTripRepositoryFake $trips,
        CompleteEndDateLegRepositoryFake $legs,
        ?CompleteEndDateCommercialLookupFake $commercial = null,
        ?EstadoFacturacionDeViaje $estadoFacturacion = null,
        ?CompleteEndDateUnitOfWorkFake $unitOfWork = null,
    ): CompleteTripLegEndDate {
        return new CompleteTripLegEndDate(
            $trips,
            $legs,
            $commercial ?? new CompleteEndDateCommercialLookupFake(),
            $unitOfWork ?? new CompleteEndDateUnitOfWorkFake(),
            $estadoFacturacion ?? new InMemoryEstadoFacturacionDeViaje(),
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]);
    }
}

final class CompleteEndDateTripRepositoryFake implements OperationalTripRepository
{
    public array $query = [];
    public int $saves = 0;
    public int $plannedReturnUpdates = 0;

    public function __construct(private readonly string $status)
    {
    }

    public function nextNumber(int $companyId): int { return 1; }
    public function add(Trip $trip, int $actorUserId): int { return 1; }

    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip
    {
        $this->query = [$companyId, $branchIds, $tripId];
        if ($companyId !== 5 || $tripId !== 55) {
            return null;
        }
        if ($branchIds !== null && ! in_array(10, $branchIds, true)) {
            return null;
        }

        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            $this->status,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-11-05 18:00:00'),
            new DateTimeImmutable('2026-11-01 08:00:00'),
            $this->status === Trip::FINALIZADO ? new DateTimeImmutable('2026-11-05 18:00:00') : null,
            145_300,
            $this->status === Trip::FINALIZADO ? 145_620 : null,
            [
                new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-11-01 08:00:00')),
                new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-11-01 08:00:00')),
            ],
            [
                new TripStop(1, TripStop::CARGA, 'Rosario'),
                new TripStop(2, TripStop::DESCARGA, 'Córdoba'),
            ],
            '',
        );
    }

    public function save(Trip $trip, int $actorUserId): void { $this->saves++; }
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void { $this->plannedReturnUpdates++; }
}

final class CompleteEndDateLegRepositoryFake implements TripLegRepository
{
    public bool $belongs = true;
    public bool $annulled = false;
    public bool $completeResult = true;
    public ?array $completed = null;
    public int $updates = 0;
    public int $corrections = 0;

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int { return 1; }
    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void { $this->updates++; }
    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void { $this->corrections++; }
    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool { return $this->belongs; }
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool { return $this->annulled; }
    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array { return []; }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return []; }

    public function completeEndDate(
        int $companyId,
        int $branchId,
        int $tripId,
        int $legId,
        DateTimeImmutable $endDate,
        int $actorUserId,
        string $reason,
    ): bool {
        $this->completed = [$companyId, $branchId, $tripId, $legId, $endDate->format('Y-m-d'), $actorUserId, $reason];

        return $this->completeResult;
    }

    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return null; }
}

final class CompleteEndDateCommercialLookupFake implements TripLegCommercialLookup
{
    public CompleteEndDateTripLegCommercialData $data;

    public function __construct()
    {
        $this->data = new CompleteEndDateTripLegCommercialData();
    }

    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData
    {
        return new TripLegCommercialData(
            null,
            'Rosario',
            'Córdoba',
            null,
            null,
            $this->data->startDate,
            $this->data->endDate,
            'ARS',
            1.0,
            1_000_000.0,
        );
    }

    public function activeLegIds(int $companyId, int $tripId): array
    {
        return [9];
    }
}

final class CompleteEndDateTripLegCommercialData
{
    public ?DateTimeImmutable $startDate;
    public ?DateTimeImmutable $endDate;

    public function __construct()
    {
        $this->startDate = new DateTimeImmutable('2026-11-02');
        $this->endDate = null;
    }
}

final class CompleteEndDateUnitOfWorkFake implements TripsUnitOfWork
{
    public int $calls = 0;

    public function transactional(callable $operation): mixed
    {
        $this->calls++;

        return $operation();
    }
}
