<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\FinishTrip;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripReadingRecorder;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;

final class FinishTripTest extends TestCase
{
    public function testClosesTripAndRecordsReading(): void
    {
        $trips = new FinishTripRepositoryFake();
        $readings = new FinishTripReadingFake();
        $handler = new FinishTrip($trips, new FinishTripLegsFake(), $readings, new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        $at = new DateTimeImmutable('2026-10-21 18:30:00');
        $handler->execute($this->actor(['viajes.operar']), 55, $at, 145_700);

        self::assertSame(Trip::FINALIZADO, $trips->trip->status());
        self::assertSame(145_700, $trips->trip->returnKm());
        self::assertSame(7, $readings->equipmentId);
        self::assertSame(145_700, $readings->kilometers);
        self::assertSame('2026-10-21 00:00:00', $readings->at?->format('Y-m-d H:i:s'));
        self::assertSame('Viaje #42', $readings->reference);
    }

    public function testRejectsClosingWhenAnyLegStillHasMissingEndDate(): void
    {
        $trips = new FinishTripRepositoryFake();
        $readings = new FinishTripReadingFake();
        $legs = new FinishTripLegsFake([], [1, 2]);
        $handler = new FinishTrip($trips, $legs, $readings, new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        try {
            $handler->execute($this->actor(['viajes.operar']), 55, null, 145_700);
            self::fail('No se puede cerrar el viaje con tramos sin fecha de fin.');
        } catch (DomainException $exception) {
            self::assertSame(
                'Cargá la fecha de fin de todos los tramos antes de cerrar el viaje. Faltan los tramos: 1, 2.',
                $exception->getMessage(),
            );
        }

        self::assertSame(Trip::EN_CURSO, $trips->trip->status());
        self::assertSame(0, $trips->saves, 'No debe guardar el viaje.');
        self::assertNull($readings->equipmentId, 'No debe registrar la lectura.');
    }

    public function testClosesWhenAllLegsHaveEndDate(): void
    {
        $trips = new FinishTripRepositoryFake();
        $readings = new FinishTripReadingFake();
        $handler = new FinishTrip($trips, new FinishTripLegsFake([], []), $readings, new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        $handler->execute($this->actor(['viajes.operar']), 55, null, 145_700);

        self::assertSame(Trip::FINALIZADO, $trips->trip->status());
        self::assertSame(1, $trips->saves);
        self::assertSame(7, $readings->equipmentId);
    }

    public function testUsaLaFechaDelRelojCuandoNoSeInformaElRegreso(): void
    {
        $trips = new FinishTripRepositoryFake();
        $readings = new FinishTripReadingFake();
        $handler = new FinishTrip($trips, new FinishTripLegsFake(), $readings, new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        $handler->execute($this->actor(['viajes.operar']), 55, null, 145_700);

        self::assertSame('2026-10-21 00:00:00', $trips->trip->actualReturn()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-10-21 00:00:00', $readings->at?->format('Y-m-d H:i:s'));
    }

    public function testRejectsPlannedTrip(): void
    {
        $trips = new FinishTripRepositoryFake(Trip::PLANIFICADO);
        $handler = new FinishTrip($trips, new FinishTripLegsFake(), new FinishTripReadingFake(), new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('en curso');

        $handler->execute($this->actor(['viajes.operar']), 55, null, 145_700);
    }

    public function testRejectsClosingWhenAnyLegStillHasMissingAmounts(): void
    {
        $trips = new FinishTripRepositoryFake();
        $legs = new FinishTripLegsFake([1, 3]);
        $handler = new FinishTrip($trips, $legs, new FinishTripReadingFake(), new FinishTripUnitOfWorkFake(), new FinishTripClockFake());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Completá el flete de liquidación de todos los tramos antes de cerrar el viaje. Faltan los tramos: 1, 3');

        $handler->execute($this->actor(['viajes.operar']), 55, null, 145_700);
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], $permissions, [10]);
    }
}

final class FinishTripRepositoryFake implements OperationalTripRepository
{
    public Trip $trip;
    public int $saves = 0;

    public function __construct(string $status = Trip::EN_CURSO)
    {
        $this->trip = Trip::reconstitute(
            55,
            5,
            10,
            42,
            $status,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-10-21 18:00:00'),
            $status === Trip::EN_CURSO ? new DateTimeImmutable('2026-10-20 08:00:00') : null,
            null,
            $status === Trip::EN_CURSO ? 145_300 : null,
            null,
            [
                new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-10-20 08:00:00')),
                new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-10-20 08:00:00')),
            ],
            [
                new TripStop(1, TripStop::CARGA, 'Rosario'),
                new TripStop(2, TripStop::DESCARGA, 'Córdoba'),
            ],
            '',
        );
    }

    public function nextNumber(int $companyId): int { return 1; }
    public function add(Trip $trip, int $actorUserId): int { return 1; }
    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip { return $this->trip; }
    public function save(Trip $trip, int $actorUserId): void { $this->saves++; }
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void {}
}

final class FinishTripLegsFake implements TripLegRepository
{
    /** @param list<int> $missingOrders @param list<int> $missingEndDates */
    public function __construct(private array $missingOrders = [], private array $missingEndDates = [])
    {
    }

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int { return 1; }
    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void {}
    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void {}
    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool { return true; }
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool { return false; }
    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array { return $this->missingOrders; }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return $this->missingEndDates; }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool { return false; }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return null; }
}

final class FinishTripReadingFake implements TripReadingRecorder
{
    public ?int $equipmentId = null;
    public ?DateTimeImmutable $at = null;
    public ?int $kilometers = null;
    public ?string $reference = null;

    public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        $this->equipmentId = $equipmentId;
        $this->at = $at;
        $this->kilometers = $kilometers;
        $this->reference = $reference;
    }
}

final class FinishTripUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}

final class FinishTripClockFake implements TripClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-21 18:30:00');
    }
}
