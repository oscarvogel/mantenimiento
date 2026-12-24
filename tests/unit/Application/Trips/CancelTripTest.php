<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Identity\ActorContext;
use App\Application\Trips\CancelTrip;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Application\Trips\TramoComprometido;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLegCommercialData;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;

require_once __DIR__ . '/TripCommercialForecastSpy.php';

final class CancelTripTest extends TestCase
{
    public function testCancelsPlannedTripWithReasonAndAuthorship(): void
    {
        $trip = $this->plannedTrip();
        $repository = new CancelTripRepositoryFake($trip);
        $handler = $this->handler($repository);

        $handler->execute($this->actor(['viajes.operar'], [10]), 55, 'El cliente suspendió la carga.');

        self::assertSame([5, [10], 55], $repository->findQuery);
        self::assertNotNull($repository->saved);
        self::assertSame(Trip::CANCELADO, $repository->saved->status());
        self::assertSame('El cliente suspendió la carga.', $repository->saved->cancellationReason());
    }

    public function testCancellingTheTripNotifiesTheCustomerAccount(): void
    {
        $spy = new TripCommercialForecastSpy();
        $handler = $this->handler(new CancelTripRepositoryFake($this->plannedTrip()), null, $spy);

        $handler->execute($this->actor(['viajes.operar'], [10]), 55, 'El cliente suspendió la carga.');

        self::assertSame([['trip', 5, 55]], $spy->notices);
    }

    public function testRejectsActorWithoutOperatePermission(): void
    {
        $handler = $this->handler(new CancelTripRepositoryFake($this->plannedTrip()));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');

        $handler->execute($this->actor(['viajes.ver'], [10]), 55, 'Motivo');
    }

    public function testTreatsTripOutsideScopeAsNotFound(): void
    {
        $handler = $this->handler(new CancelTripRepositoryFake(null));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no existe');

        $handler->execute($this->actor(['viajes.operar'], [10]), 55, 'Motivo');
    }

    public function testRejectsCancellingATripWithAnAuthorizedLegWithoutSaving(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '0001-00000007', 'AUTORIZADO', '74123456789012'));
        $trip = $this->plannedTrip();
        $repository = new CancelTripRepositoryFake($trip);

        try {
            $this->handler($repository, new TramoComprometido($estados), null, new CancelTripCommercialLookupFake([9]))
                ->execute($this->actor(['viajes.operar'], [10]), 55, 'Motivo');
            self::fail('Debió rechazar la cancelación de un viaje con un tramo facturado.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('0001-00000007', $exception->getMessage());
            self::assertStringContainsString('no se puede cancelar', $exception->getMessage());
            self::assertStringNotContainsString('tramo 9', $exception->getMessage());
            self::assertStringNotContainsString('notas de crédito', $exception->getMessage());
        }

        self::assertNull($repository->saved, 'No debe guardarse nada al rechazar.');
        self::assertSame(Trip::PLANIFICADO, $trip->status());
    }

    public function testRejectsCancellingATripWithAPendingLegAndAsksToCheckItsStatusFirst(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, null, null, 'PENDIENTE', null));
        $trip = $this->plannedTrip();
        $repository = new CancelTripRepositoryFake($trip);

        try {
            $this->handler($repository, new TramoComprometido($estados), null, new CancelTripCommercialLookupFake([9]))
                ->execute($this->actor(['viajes.operar'], [10]), 55, 'Motivo');
            self::fail('Debió rechazar la cancelación de un viaje con un tramo pendiente.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('pendiente de autorización en ARCA', $exception->getMessage());
            self::assertStringContainsString('primero consultá su estado', $exception->getMessage());
        }

        self::assertNull($repository->saved, 'No debe guardarse nada al rechazar.');
        self::assertSame(Trip::PLANIFICADO, $trip->status());
    }

    public function testCancelsATripWhoseOnlyLegWasRejected(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, null, null, 'RECHAZADO', null));
        $repository = new CancelTripRepositoryFake($this->plannedTrip());

        $this->handler($repository, new TramoComprometido($estados), null, new CancelTripCommercialLookupFake([9]))
            ->execute($this->actor(['viajes.operar'], [10]), 55, 'Se rechazó la factura');

        self::assertNotNull($repository->saved);
        self::assertSame(Trip::CANCELADO, $repository->saved->status());
    }

    private function handler(
        CancelTripRepositoryFake $repository,
        ?TramoComprometido $comprometidos = null,
        ?TripCommercialForecastSpy $forecast = null,
        ?CancelTripCommercialLookupFake $lookup = null,
    ): CancelTrip {
        return new CancelTrip(
            $repository,
            new CancelTripUnitOfWorkFake(),
            $comprometidos ?? new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            $lookup ?? new CancelTripCommercialLookupFake(),
            $forecast,
        );
    }

    /** @param list<string> $permissions @param list<int> $branches */
    private function actor(array $permissions, array $branches): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], $permissions, $branches);
    }

    private function plannedTrip(): Trip
    {
        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            Trip::PLANIFICADO,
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
}

final class CancelTripRepositoryFake implements OperationalTripRepository
{
    public array $findQuery = [];
    public ?Trip $saved = null;

    public function __construct(private ?Trip $trip)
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
        $this->findQuery = [$companyId, $branchIds, $tripId];

        return $this->trip;
    }

    public function save(Trip $trip, int $actorUserId): void
    {
        $this->saved = $trip;
    }

    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void
    {
    }

    public function updateDetails(Trip $trip, int $actorUserId): void
    {
    }

    public function conflicts(
        int $companyId,
        array $equipmentIds,
        array $employeeIds,
        DateTimeImmutable $from,
        ?DateTimeImmutable $to,
        ?int $excludeTripId = null,
    ): array {
        return [];
    }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void {}
}

final class CancelTripCommercialLookupFake implements TripLegCommercialLookup
{
    /** @param list<int> $activeLegIds */
    public function __construct(private readonly array $activeLegIds = [])
    {
    }

    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData
    {
        return null;
    }

    public function activeLegIds(int $companyId, int $tripId): array
    {
        return $this->activeLegIds;
    }
}

final class CancelTripUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}
