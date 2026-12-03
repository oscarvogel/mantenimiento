<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\ConfirmTripFuelConsumption;
use App\Application\Trips\FuelConsumptionReportRow;
use App\Application\Trips\Port\FuelConsumptionReportReader;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripClock;
use App\Application\Trips\Port\TripCostRepository;
use App\Application\Trips\Port\TripFleetLookup;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Application\Trips\PreviewTripFuelConsumption;
use App\Application\Trips\TripFuelConsumptionImportPlanner;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripExpense;
use App\Domain\Trips\TripFuelDestination;
use App\Domain\Trips\TripFuelLoad;
use App\Domain\Trips\TripMoney;
use App\Domain\Trips\TripOtherEarning;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;

final class TripFuelConsumptionImportTest extends TestCase
{
    private const PLATE = 'AB123CD';

    public function testPlannerImportsOnlyTheTripTruckInsideItsDates(): void
    {
        $plan = (new TripFuelConsumptionImportPlanner())->plan(
            $this->trip(),
            self::PLATE,
            [
                $this->row(2, '2026-11-15 11:47:30', 40.64, 96341.184, '4777-00141071'),
                $this->row(3, '2026-11-22 09:13:57', 237.51, 563041.206, '3849-00064359'),
                $this->row(4, '2026-11-15 11:33:27', 408.97, 969504.282, '4777-00141070', 'OTRO123'),
            ],
            [],
            new DateTimeImmutable('2026-11-20 12:00:00'),
        );

        self::assertSame(1, $plan['summary']['importable']);
        self::assertSame(1, $plan['summary']['excluded_date']);
        self::assertSame(1, $plan['summary']['excluded_plate']);
        self::assertSame(self::PLATE, $plan['rows'][0]['patente']);
        self::assertTrue($plan['rows'][0]['importable']);
        self::assertSame(TripFuelDestination::Tractor->value, $plan['rows'][0]['destino']);
        self::assertSame(40.64, $plan['rows'][0]['litros']);
    }

    public function testPlannerDetectsExistingAndRepeatedLoads(): void
    {
        $existing = [[
            'id' => 1,
            'fecha' => '2026-11-15 11:47:30',
            'litros' => 40.64,
            'importe' => 96341.184,
            'comprobante' => '4777-00141071',
        ]];

        $plan = (new TripFuelConsumptionImportPlanner())->plan(
            $this->trip(),
            self::PLATE,
            [
                $this->row(2, '2026-11-15 11:47:30', 40.64, 96341.184, '4777-00141071'),
                $this->row(3, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-1'),
                $this->row(4, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-1'),
            ],
            $existing,
            new DateTimeImmutable('2026-11-20 12:00:00'),
        );

        self::assertSame(1, $plan['summary']['importable']);
        self::assertSame(2, $plan['summary']['duplicate']);
    }

    public function testPlannerRejectsUnknownProductsAndForeignCurrencies(): void
    {
        $plan = (new TripFuelConsumptionImportPlanner())->plan(
            $this->trip(),
            self::PLATE,
            [
                $this->row(2, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-1', self::PLATE, 'NAFTA SUPER'),
                $this->row(3, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-2', self::PLATE, 'D.DIESEL 500', 'USD'),
                $this->row(4, '2026-11-16 08:00:00', 10.0, 20000.0, 'REP-3', self::PLATE, 'UREA 33%'),
            ],
            [],
            new DateTimeImmutable('2026-11-20 12:00:00'),
        );

        self::assertSame(1, $plan['summary']['importable']);
        self::assertSame(2, $plan['summary']['invalid']);
        self::assertSame(TripFuelDestination::Urea->value, $plan['rows'][2]['destino']);
    }

    public function testPreviewClassifiesRowsWithoutSaving(): void
    {
        $costs = new FuelImportCostRepositoryFake();
        $costs->existing = [[
            'id' => 1,
            'fecha' => '2026-11-15 11:47:30',
            'litros' => 40.64,
            'importe' => 96341.184,
            'comprobante' => '4777-00141071',
        ]];
        $useCase = new PreviewTripFuelConsumption(
            new FuelImportTripRepositoryFake($this->trip()),
            new FuelImportFleetFake(),
            $costs,
            new FuelImportReaderFake([
                $this->row(2, '2026-11-15 11:47:30', 40.64, 96341.184, '4777-00141071'),
                $this->row(3, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-1'),
            ]),
            new FuelImportClockFake(new DateTimeImmutable('2026-11-20 12:00:00')),
            new TripFuelConsumptionImportPlanner(),
        );

        $preview = $useCase->execute($this->actor(), 55, '/tmp/reporte.xlsx');

        self::assertSame(self::PLATE, $preview['plate']);
        self::assertSame(1, $preview['summary']['importable']);
        self::assertSame(1, $preview['summary']['duplicate']);
        self::assertCount(0, $costs->fuels);
    }

    public function testConfirmImportsOnlyImportableRowsAndRechecksDuplicates(): void
    {
        $costs = new FuelImportCostRepositoryFake();
        $costs->existing = [[
            'id' => 1,
            'fecha' => '2026-11-15 11:47:30',
            'litros' => 40.64,
            'importe' => 96341.184,
            'comprobante' => '4777-00141071',
        ]];
        $unitOfWork = new FuelImportUnitOfWorkFake();
        $useCase = new ConfirmTripFuelConsumption(
            new FuelImportTripRepositoryFake($this->trip()),
            new FuelImportFleetFake(),
            $costs,
            new FuelImportReaderFake([
                $this->row(2, '2026-11-15 11:47:30', 40.64, 96341.184, '4777-00141071'),
                $this->row(3, '2026-11-16 08:00:00', 100.0, 200000.0, 'REP-1'),
                $this->row(4, '2026-11-16 08:00:00', 50.0, 100000.0, 'REP-2', 'OTRO123'),
            ]),
            new FuelImportClockFake(new DateTimeImmutable('2026-11-20 12:00:00')),
            new TripFuelConsumptionImportPlanner(),
            $unitOfWork,
        );

        $result = $useCase->execute($this->actor(), 55, '/tmp/reporte.xlsx');

        self::assertSame(1, $unitOfWork->calls);
        self::assertSame(1, $result['imported']);
        self::assertSame(2, $result['skipped']);
        self::assertCount(1, $costs->fuels);
        $load = $costs->fuels[0];
        self::assertSame(100.0, $load->liters());
        self::assertSame(200000.0, $load->money()?->amount());
        self::assertSame('ARS', $load->money()?->currency());
        self::assertNull($load->odometer());
        self::assertSame('REP-1', $load->receipt());
        self::assertSame(TripFuelDestination::Tractor, $load->destination());
        self::assertStringContainsString('Producto: D.DIESEL 500', (string) $load->notes());
    }

    private function row(
        int $line,
        string $date,
        float $liters,
        float $amount,
        string $receipt,
        string $plate = self::PLATE,
        string $product = 'D.DIESEL 500',
        string $currency = 'ARS',
    ): FuelConsumptionReportRow {
        return new FuelConsumptionReportRow(
            $line,
            new DateTimeImmutable($date),
            $liters,
            $amount,
            $plate,
            '01067 - ESTACION DEMO',
            $receipt,
            $product,
            'PEREZ, JUAN',
            $currency,
            1234,
            [],
            true,
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, true, [], ['viajes.operar'], []);
    }

    private function trip(): Trip
    {
        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            Trip::EN_CURSO,
            new DateTimeImmutable('2026-11-14 00:00:00'),
            null,
            new DateTimeImmutable('2026-11-14 08:00:00'),
            null,
            null,
            null,
            [
                new TripAssignment(TripAssignment::TRACTOR, 7, new DateTimeImmutable('2026-11-14 08:00:00')),
                new TripAssignment(TripAssignment::CHOFER, 11, new DateTimeImmutable('2026-11-14 08:00:00')),
            ],
            [
                new TripStop(1, TripStop::CARGA, 'Rosario'),
                new TripStop(2, TripStop::DESCARGA, 'Córdoba'),
            ],
            '',
        );
    }
}

final class FuelImportReaderFake implements FuelConsumptionReportReader
{
    /** @param list<FuelConsumptionReportRow> $rows */
    public function __construct(private readonly array $rows)
    {
    }

    public function read(string $path): array
    {
        return $this->rows;
    }
}

final class FuelImportClockFake implements TripClock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class FuelImportFleetFake implements TripFleetLookup
{
    public function equipment(int $companyId, int $equipmentId): ?array
    {
        return [
            'id' => $equipmentId,
            'branchId' => 10,
            'label' => 'AB123CD · T01',
            'plate' => 'AB123CD',
            'trailer' => false,
            'tractor' => true,
        ];
    }

    public function driver(int $companyId, int $employeeId): ?array
    {
        return ['id' => $employeeId, 'label' => 'Chofer', 'active' => true];
    }
}

final class FuelImportUnitOfWorkFake implements TripsUnitOfWork
{
    public int $calls = 0;

    public function transactional(callable $operation): mixed
    {
        $this->calls++;

        return $operation();
    }
}

final class FuelImportTripRepositoryFake implements OperationalTripRepository
{
    public function __construct(private readonly Trip $trip)
    {
    }

    public function nextNumber(int $companyId): int
    {
        return 1;
    }

    public function add(Trip $trip, int $actorUserId): int
    {
        return 1;
    }

    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip
    {
        if ($companyId !== $this->trip->companyId() || $tripId !== $this->trip->id()) {
            return null;
        }

        return $branchIds === null || in_array($this->trip->branchId(), $branchIds, true) ? $this->trip : null;
    }

    public function save(Trip $trip, int $actorUserId): void
    {
    }

    public function updateDetails(Trip $trip, int $actorUserId): void
    {
    }

    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void
    {
    }

    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void
    {
    }

    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array
    {
        return [];
    }
}

final class FuelImportCostRepositoryFake implements TripCostRepository
{
    /** @var list<TripFuelLoad> */
    public array $fuels = [];

    /** @var list<array<string,mixed>> */
    public array $existing = [];

    public function addFuel(int $tripId, int $companyId, int $branchId, TripFuelLoad $load, int $actorUserId, ?int $legId = null): int
    {
        $this->fuels[] = $load;

        return count($this->fuels);
    }

    public function fuelLoadsForDuplicateCheck(int $tripId, int $companyId): array
    {
        return $this->existing;
    }

    public function addExpense(int $tripId, int $companyId, int $branchId, TripExpense $expense, int $actorUserId, ?int $legId = null): int
    {
        return 1;
    }

    public function addCashMovement(int $tripId, int $companyId, int $branchId, TripCashMovement $movement, int $actorUserId): int
    {
        return 1;
    }

    public function updateFuel(int $tripId, int $companyId, int $movementId, TripFuelLoad $load, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool
    {
        return true;
    }

    public function updateExpense(int $tripId, int $companyId, int $movementId, TripExpense $expense, int $actorUserId, ?int $legId = null, ?string $changeReason = null): bool
    {
        return true;
    }

    public function updateCashMovement(int $tripId, int $companyId, int $movementId, TripCashMovement $movement, int $actorUserId, ?string $changeReason = null): bool
    {
        return true;
    }

    public function softDeleteFuel(int $tripId, int $companyId, int $movementId, int $actorUserId): bool
    {
        return true;
    }

    public function softDeleteExpense(int $tripId, int $companyId, int $movementId, int $actorUserId): bool
    {
        return true;
    }

    public function softDeleteCashMovement(int $tripId, int $companyId, int $movementId, int $actorUserId): bool
    {
        return true;
    }

    public function reattributeCompanyExpensesToCash(int $tripId, int $companyId, int $actorUserId): int
    {
        return 0;
    }

    public function addOtherEarning(int $tripId, int $companyId, int $branchId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null): int
    {
        return 1;
    }

    public function updateOtherEarning(int $tripId, int $companyId, int $movementId, TripOtherEarning $earning, int $actorUserId, ?int $logbookEntryId = null, ?string $changeReason = null): bool
    {
        return true;
    }

    public function softDeleteOtherEarning(int $tripId, int $companyId, int $movementId, int $actorUserId): bool
    {
        return true;
    }

    public function logbookEntryIdForEarning(int $tripId, int $companyId, int $movementId): ?int
    {
        return null;
    }

    public function findCashMovement(int $tripId, int $companyId, int $movementId): ?array
    {
        return null;
    }

    public function findFuelLoad(int $tripId, int $companyId, int $movementId): ?array
    {
        return null;
    }

    public function findExpense(int $tripId, int $companyId, int $movementId): ?array
    {
        return null;
    }

    public function findOtherEarning(int $tripId, int $companyId, int $movementId): ?array
    {
        return null;
    }

    public function suspiciousHistoricalMovements(int $companyId): array
    {
        return [];
    }
}
