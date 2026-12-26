<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Identity\ActorContext;
use App\Application\Trips\AddTripLegCommand;
use App\Application\Trips\FinishTrip;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripLocalityLookup;
use App\Application\Trips\Port\TripReadingRecorder;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Application\Trips\TramoComprometido;
use App\Application\Trips\UpdateTripLeg;
use App\Application\Trips\UpdateTripLegCommand;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripLegCommercialData;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;

final class UpdateTripLegCompromisedThenFinishTripTest extends TestCase
{
    public function testEditsTheLiquidationOfABilledLegAndThenFinishesTheTrip(): void
    {
        $trip = Trip::reconstitute(
            55,
            5,
            10,
            42,
            Trip::EN_CURSO,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-10-21 18:00:00'),
            new DateTimeImmutable('2026-10-20 08:00:00'),
            null,
            145_300,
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
        $trips = new CompromisedFinishTripRepositoryFake($trip);
        $legs = new CompromisedFinishLegsFake();
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '0001-00000042', 'AUTORIZADO', '74123456789012'));
        $commercial = new CompromisedCommercialLookupFake(new TripLegCommercialData(
            3,
            'Rosario',
            'Córdoba',
            1,
            2,
            null,
            null,
            'ARS',
            1.0,
            1_000_000.0,
        ));
        $unitOfWork = new CompromisedFinishUnitOfWorkFake();

        $edit = new UpdateTripLeg(
            $trips,
            $legs,
            new CompromisedDirectoryFake(),
            new CompromisedLocalityFake(),
            $unitOfWork,
            new TramoComprometido($estados),
            $commercial,
        );
        $edit->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
            55, 'Rosario', 'Córdoba', 1_000_000, 900_000, 320, 3, 'ARS', 1.0, 'Carga de soja', 947, 30, 1, 2,
        )));
        self::assertNotNull($legs->updated);
        self::assertSame(900_000.0, $legs->updated->liquidation()->amount());
        self::assertSame(1_000_000.0, $legs->updated->invoice()->amount());
        self::assertSame(1, $unitOfWork->committed);

        $readings = new CompromisedReadingFake();
        $finish = new FinishTrip($trips, $legs, $readings, $unitOfWork, new CompromisedClockFake());
        $finish->execute($this->actor(), 55, new DateTimeImmutable('2026-10-21 18:30:00'), 145_700);

        self::assertSame(Trip::FINALIZADO, $trip->status());
        self::assertSame(145_700, $readings->kilometers);
        self::assertSame(2, $unitOfWork->committed, 'La edición y el cierre corren cada uno en su transacción.');
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.operar'], [10]);
    }
}

final class CompromisedFinishTripRepositoryFake implements OperationalTripRepository
{
    public function __construct(private readonly Trip $trip)
    {
    }

    public function nextNumber(int $companyId): int { return 1; }
    public function add(Trip $trip, int $actorUserId): int { return 1; }
    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip { return $this->trip; }
    public function save(Trip $trip, int $actorUserId): void {}
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void {}
}

final class CompromisedFinishLegsFake implements TripLegRepository
{
    public ?TripLeg $updated = null;

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int { return 1; }
    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void
    {
        $this->updated = $leg;
    }
    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void {}
    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool { return true; }
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool { return false; }
    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array { return []; }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return new DateTimeImmutable('2026-10-21'); }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return []; }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool { return false; }
}

final class CompromisedCommercialLookupFake implements TripLegCommercialLookup
{
    public function __construct(private readonly TripLegCommercialData $data)
    {
    }

    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData
    {
        return $this->data;
    }

    public function activeLegIds(int $companyId, int $tripId): array
    {
        return [9];
    }
}

final class CompromisedDirectoryFake implements TripDirectoryLookup
{
    public function customerExists(int $companyId, int $customerId): bool { return true; }
    public function loadUnitExists(int $companyId, int $loadUnitId): bool { return true; }
    public function addressBelongsToCustomer(int $companyId, int $customerId, int $addressId): bool { return true; }
    public function expenseCategoryExists(int $companyId, int $categoryId): bool { return true; }
    public function paymentMethodExists(int $companyId, int $paymentMethodId): bool { return true; }
    public function concept(int $companyId, int $conceptId): ?array { return null; }
    public function currencyExists(string $code): bool { return true; }
    public function exchangeRateFor(int $companyId, string $currency): ?float { return 1.0; }
}

final class CompromisedLocalityFake implements TripLocalityLookup
{
    public function search(string $query, int $limit = 30): array { return []; }
    public function find(int $localityId): ?array
    {
        return ['id' => $localityId, 'name' => match ($localityId) { 1 => 'Rosario', 2 => 'Córdoba', default => 'Localidad ' . $localityId }, 'label' => 'Localidad QA'];
    }
    public function provinces(): array { return []; }
}

final class CompromisedReadingFake implements TripReadingRecorder
{
    public ?int $kilometers = null;

    public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        $this->kilometers = $kilometers;
    }
}

final class CompromisedFinishUnitOfWorkFake implements TripsUnitOfWork
{
    public int $committed = 0;

    public function transactional(callable $operation): mixed
    {
        $result = $operation();
        $this->committed++;

        return $result;
    }
}

final class CompromisedClockFake implements TripClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-10-21 18:30:00');
    }
}
