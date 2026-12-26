<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\AddTripLeg;
use App\Application\Trips\AddTripLegCommand;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripLocalityLookup;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TripCommercialForecastSpy.php';

final class AddTripLegTest extends TestCase
{
    public function testAddsLegInsideTripScope(): void
    {
        $trips = new AddLegTripRepositoryFake(Trip::PLANIFICADO);
        $legs = new AddLegRepositoryFake();
        $handler = new AddTripLeg($trips, $legs, new AddLegDirectoryFake(), new AddLegLocalityFake(), new AddLegUnitOfWorkFake());

        $id = $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            1_000_000,
            800_000,
            320,
            3,
            'ARS',
            1.0,
            'Carga de soja',
            947,
            30,
            1,
            2,
        ));

        self::assertSame(1, $id);
        self::assertNotNull($legs->leg);
        self::assertSame('Rosario', $legs->leg->origin());
        self::assertSame(800_000.0, $legs->leg->liquidation()->amount());
        self::assertSame(112_000.0, $legs->leg->commission(14.0));
        self::assertSame(55, $trips->trip->id());
    }

    public function testTheNewLegIsNotifiedToTheCustomerAccountInsideTheTransaction(): void
    {
        $spy = new TripCommercialForecastSpy();
        $handler = new AddTripLeg(new AddLegTripRepositoryFake(Trip::PLANIFICADO), new AddLegRepositoryFake(), new AddLegDirectoryFake(), new AddLegLocalityFake(), new AddLegUnitOfWorkFake(), $spy);

        $id = $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(55, 'Rosario', 'Córdoba', 1_000_000, 800_000, 320, 3, 'ARS', 1.0, null, 947, 30, 1, 2));

        self::assertSame([['leg', 5, $id]], $spy->notices);
    }

    public function testElRegresoEstimadoSeCompletaConLaFechaDelUltimoTramo(): void
    {
        $trips = new AddLegTripRepositoryFake(Trip::EN_CURSO);
        $legs = new AddLegRepositoryFake();
        $legs->lastLegEndDate = new DateTimeImmutable('2026-10-25 00:00:00');
        $handler = new AddTripLeg($trips, $legs, new AddLegDirectoryFake(), new AddLegLocalityFake(), new AddLegUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            1_000_000,
            800_000,
            320,
            3,
            'ARS',
            1.0,
            'Carga de soja',
            947,
            30,
            1,
            2,
        ));

        self::assertNotNull($trips->plannedReturn);
        self::assertSame('2026-10-25 00:00:00', $trips->plannedReturn->format('Y-m-d H:i:s'));
    }

    public function testRejectsClosedTrip(): void
    {
        $handler = new AddTripLeg(
            new AddLegTripRepositoryFake(Trip::FINALIZADO),
            new AddLegRepositoryFake(),
            new AddLegDirectoryFake(),
            new AddLegLocalityFake(),
            new AddLegUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cerrado');

        $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(55, 'Rosario', 'Córdoba', 1, 1, 0, 3, 'ARS', 1, null, 947, null, 1, 2));
    }

    public function testCommandParsesAmountsAndCurrency(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => ' Rosario ',
            'destino' => ' Córdoba ',
            'km' => '320,5',
            'flete_facturacion' => '1000000',
            'flete_liquidacion' => '800000',
            'moneda' => 'ars',
            'cotizacion' => '1',
            'cliente_id' => '3',
            'codigo_origen_destino' => '947',
            'toneladas' => '24,5',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
        ]);

        self::assertSame(55, $command->tripId);
        self::assertSame('Rosario', $command->origin);
        self::assertSame(1_000_000.0, $command->invoiceAmount);
        self::assertSame(320.5, $command->kilometers);
        self::assertSame('ARS', $command->currency);
        self::assertSame(947, $command->originDestinationCode);
        self::assertSame(24.5, $command->tonnes);
        self::assertSame(1, $command->originLocalityId);
        self::assertSame(2, $command->destinationLocalityId);
    }

    public function testCommandAcceptsLegWithoutAmounts(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
        ]);

        self::assertNull($command->invoiceAmount);
        self::assertNull($command->liquidationAmount);
    }

    public function testCommandParsesTheLegDates(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'fecha_inicio' => '2026-11-02',
            'fecha_fin' => '2026-11-04 18:00:00',
        ]);

        self::assertSame('2026-11-02', $command->startDate?->format('Y-m-d'));
        self::assertSame('2026-11-04', $command->endDate?->format('Y-m-d'));
    }

    public function testCommandRejectsAnInvalidLegDate(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('fecha de inicio');

        AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'fecha_inicio' => 'el martes',
        ]);
    }

    public function testTheLiquidationInheritsTheInvoiceCurrencyByDefault(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'flete_facturacion' => '4700',
            'flete_liquidacion' => '4000',
            'moneda' => 'USD',
            'cotizacion' => '1250',
        ]);

        self::assertSame('USD', $command->liquidation()->currency());
        self::assertSame(1_250.0, $command->liquidation()->exchangeRate());
        self::assertSame(5_000_000.0, $command->liquidation()->amountArs());
    }

    public function testTheLiquidationCanBeLoadedInPesosWhileTheInvoiceIsInDollars(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'flete_facturacion' => '4700',
            'flete_liquidacion' => '5875000',
            'moneda' => 'USD',
            'cotizacion' => '1250',
            'moneda_liquidacion' => 'ARS',
        ]);

        self::assertSame('USD', $command->invoice()->currency());
        self::assertSame(5_875_000.0, $command->invoice()->amountArs());
        self::assertSame('ARS', $command->liquidation()->currency());
        self::assertSame(1.0, $command->liquidation()->exchangeRate());
        self::assertSame(5_875_000.0, $command->liquidation()->amountArs());
    }

    public function testTheLiquidationCanBeLoadedInAnotherForeignCurrency(): void
    {
        $command = AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'flete_facturacion' => '4700',
            'flete_liquidacion' => '30000',
            'moneda' => 'USD',
            'cotizacion' => '1250',
            'moneda_liquidacion' => 'BRL',
            'cotizacion_liquidacion' => '210',
        ]);

        self::assertSame('BRL', $command->liquidation()->currency());
        self::assertSame(210.0, $command->liquidation()->exchangeRate());
        self::assertSame(6_300_000.0, $command->liquidation()->amountArs());
    }

    public function testRejectsALiquidationInAnotherCurrencyWithoutRate(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cotización a ARS');

        AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'flete_liquidacion' => '30000',
            'moneda' => 'USD',
            'cotizacion' => '1250',
            'moneda_liquidacion' => 'BRL',
        ]);
    }

    public function testRejectsAnInvoiceInAnotherCurrencyWithoutRate(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cotización a ARS');

        AddTripLegCommand::fromInput([
            'viaje_id' => '55',
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente_id' => '3',
            'localidad_origen_id' => '1',
            'localidad_destino_id' => '2',
            'flete_facturacion' => '4700',
            'moneda' => 'USD',
        ]);
    }

    public function testRejectsALiquidationCurrencyThatIsNotAvailable(): void
    {
        $handler = new AddTripLeg(
            new AddLegTripRepositoryFake(Trip::PLANIFICADO),
            new AddLegRepositoryFake(),
            new AddLegDirectoryFake(),
            new AddLegLocalityFake(),
            new AddLegUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('moneda de liquidación');

        $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            4_700,
            5_875_000,
            null,
            3,
            'USD',
            1_250.0,
            null,
            null,
            null,
            1,
            2,
            null,
            null,
            'XXX',
            1.0,
        ));
    }

    public function testAddsALegWithTheLiquidationInPesos(): void
    {
        $trips = new AddLegTripRepositoryFake(Trip::PLANIFICADO);
        $legs = new AddLegRepositoryFake();
        $handler = new AddTripLeg($trips, $legs, new AddLegDirectoryFake(), new AddLegLocalityFake(), new AddLegUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            4_700,
            5_875_000,
            320,
            3,
            'USD',
            1_250.0,
            'Carga de soja',
            947,
            30,
            1,
            2,
            null,
            null,
            'ARS',
        ));

        self::assertNotNull($legs->leg);
        self::assertSame('USD', $legs->leg->invoice()->currency());
        self::assertSame(5_875_000.0, $legs->leg->invoice()->amountArs());
        self::assertSame('ARS', $legs->leg->liquidation()->currency());
        self::assertSame(5_875_000.0, $legs->leg->liquidation()->amountArs());
        self::assertSame(822_500.0, $legs->leg->commission(14.0));
    }

    public function testAddsLegWithItsDates(): void
    {
        $trips = new AddLegTripRepositoryFake(Trip::PLANIFICADO);
        $legs = new AddLegRepositoryFake();
        $handler = new AddTripLeg($trips, $legs, new AddLegDirectoryFake(), new AddLegLocalityFake(), new AddLegUnitOfWorkFake());

        $handler->execute($this->actor(['viajes.operar']), new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            null,
            null,
            null,
            3,
            'ARS',
            1.0,
            null,
            null,
            null,
            1,
            2,
            new DateTimeImmutable('2026-11-02'),
            new DateTimeImmutable('2026-11-04'),
        ));

        self::assertNotNull($legs->leg);
        self::assertSame('2026-11-02', $legs->leg->startDate()?->format('Y-m-d'));
        self::assertSame('2026-11-04', $legs->leg->endDate()?->format('Y-m-d'));
    }

    /** @param list<string> $permissions */
    private function actor(array $permissions): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], $permissions, [10]);
    }
}

final class AddLegTripRepositoryFake implements OperationalTripRepository
{
    public Trip $trip;
    public ?DateTimeImmutable $plannedReturn = null;

    public function __construct(string $status)
    {
        $this->trip = Trip::reconstitute(
            55,
            5,
            10,
            42,
            $status,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-10-21 18:00:00'),
            null,
            null,
            null,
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
    public function save(Trip $trip, int $actorUserId): void {}
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void
    {
        $this->plannedReturn = $returnAt;
    }
}

final class AddLegRepositoryFake implements TripLegRepository
{
    public ?TripLeg $leg = null;
    public ?DateTimeImmutable $lastLegEndDate = null;

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int
    {
        $this->leg = $leg;

        return 1;
    }

    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void
    {
        $this->leg = $leg;
    }

    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void
    {
        $this->leg = $leg;
    }

    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool
    {
        return true;
    }

    public function isAnnulled(int $companyId, int $tripId, int $legId): bool
    {
        return false;
    }

    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array
    {
        return [];
    }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable
    {
        return $this->lastLegEndDate;
    }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array
    {
        return [];
    }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool
    {
        return false;
    }
}

final class AddLegDirectoryFake implements TripDirectoryLookup
{
    public function customerExists(int $companyId, int $customerId): bool { return true; }
    public function loadUnitExists(int $companyId, int $loadUnitId): bool { return true; }
    public function addressBelongsToCustomer(int $companyId, int $customerId, int $addressId): bool { return true; }
    public function expenseCategoryExists(int $companyId, int $categoryId): bool { return true; }
    public function paymentMethodExists(int $companyId, int $paymentMethodId): bool { return true; }
    public function concept(int $companyId, int $conceptId): ?array { return null; }
    public function currencyExists(string $code): bool { return in_array($code, ['ARS', 'USD', 'BRL', 'EUR'], true); }
    public function exchangeRateFor(int $companyId, string $currency): ?float { $c = strtoupper(trim($currency)); return $c === 'ARS' ? 1.0 : 1.0; }
}

final class AddLegLocalityFake implements TripLocalityLookup
{
    public function search(string $query, int $limit = 30): array { return []; }
    public function find(int $localityId): ?array { return ['id' => $localityId, 'name' => match ($localityId) { 1 => 'Rosario', 2 => 'Córdoba', default => 'Localidad ' . $localityId }, 'label' => 'Localidad QA']; }
    public function provinces(): array { return []; }
}

final class AddLegUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}
