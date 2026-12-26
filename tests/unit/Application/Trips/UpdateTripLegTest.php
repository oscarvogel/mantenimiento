<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Identity\ActorContext;
use App\Application\Trips\AddTripLegCommand;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripLocalityLookup;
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

require_once __DIR__ . '/TripCommercialForecastSpy.php';

final class UpdateTripLegTest extends TestCase
{
    public function testUpdatesLegAmountsWhileTripIsOpen(): void
    {
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            null,
            null,
            320,
            3,
            'ARS',
            1.0,
            'Carga de soja',
            947,
            30,
            1,
            2,
        )));

        self::assertNotNull($legs->updated);
        self::assertSame(9, $legs->legId);
        self::assertNull($legs->updated->invoice()->amount());
        self::assertNull($legs->updated->liquidation()->amount());
        self::assertSame('Rosario', $legs->updated->origin());
    }

    public function testEditingTheLegNotifiesTheCustomerAccount(): void
    {
        $spy = new TripCommercialForecastSpy();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            new UpdateLegRepositoryFake(),
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
            $spy,
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(55, 'Rosario', 'Córdoba', 1_000_000, 800_000, 320, 3, 'ARS', 1.0, null, 947, 30, 1, 2)));

        self::assertSame([['leg', 5, 9]], $spy->notices);
    }

    public function testUpdatesTheLiquidationInPesosWhileTheInvoiceIsInDollars(): void
    {
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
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
        )));

        self::assertNotNull($legs->updated);
        self::assertSame('USD', $legs->updated->invoice()->currency());
        self::assertSame(5_875_000.0, $legs->updated->invoice()->amountArs());
        self::assertSame('ARS', $legs->updated->liquidation()->currency());
        self::assertSame(5_875_000.0, $legs->updated->liquidation()->amountArs());
    }

    public function testSwitchesTheDriverAgreementToPerTonneWithoutTouchingTheInvoice(): void
    {
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
        );

        $handler->execute($this->actor(), UpdateTripLegCommand::fromInput([
            'leg_id' => 9, 'viaje_id' => 55, 'cliente_id' => 3, 'localidad_origen_id' => 1, 'localidad_destino_id' => 2,
            'moneda' => 'USD', 'cotizacion' => '1250', 'flete_facturacion' => '4700',
            'moneda_liquidacion' => 'ARS', 'modo_liquidacion' => 'POR_TONELADA',
            'toneladas_liquidacion' => '30', 'precio_unitario_liquidacion' => '45000',
        ]));

        self::assertNotNull($legs->updated);
        self::assertTrue($legs->updated->liquidationBasis()->isPerTonne());
        self::assertSame(1_350_000.0, $legs->updated->liquidation()->amountArs());
        self::assertSame(189_000.0, $legs->updated->commission(14.0));
        self::assertSame(5_875_000.0, $legs->updated->invoice()->amountArs());
    }

    public function testRejectsClosedTrip(): void
    {
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::FINALIZADO),
            new UpdateLegRepositoryFake(),
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cerrado o cancelado');

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(55, 'Rosario', 'Córdoba', 1, 1, 0, 3, 'ARS', 1, null, 947, null, 1, 2)));
    }

    public function testRejectsLegFromAnotherTrip(): void
    {
        $legs = new UpdateLegRepositoryFake();
        $legs->belongs = false;
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no pertenece');

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(55, 'Rosario', 'Córdoba', 1, 1, 0, 3, 'ARS', 1, null, 947, null, 1, 2)));
    }

    public function testRejectsCommercialChangesOnAnAuthorizedLegAndNamesTheFields(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '0001-00000042', 'AUTORIZADO', '74123456789012'));
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido($estados),
            new UpdateLegCommercialLookupFake($this->storedCommercial()),
        );

        try {
            $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
                55, 'Rosario', 'Córdoba', 1_500_000, 800_000, 320, 3, 'ARS', 1.0, 'Carga de soja', 947, 30, 1, 2,
            )));
            self::fail('Debió rechazar el cambio comercial de un tramo facturado.');
        } catch (DomainException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString('El tramo ya está facturado', $message);
            self::assertStringContainsString('0001-00000042', $message);
            self::assertStringContainsString('flete de facturación', $message);
            self::assertStringContainsString('El flete de liquidación y su base sí se pueden cambiar', $message);
            self::assertStringNotContainsString('notas de crédito', $message);
        }

        self::assertNull($legs->updated, 'No debe guardarse nada al rechazar.');
    }

    public function testRejectsChangesOnAPendingLegAndAsksToCheckItsStatusFirst(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, null, null, 'PENDIENTE', null));
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido($estados),
            new UpdateLegCommercialLookupFake($this->storedCommercial()),
        );

        try {
            $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
                55, 'Rosario', 'Córdoba', 1_500_000, 800_000, 320, 3, 'ARS', 1.0, 'Carga de soja', 947, 30, 1, 2,
            )));
            self::fail('Debió rechazar el cambio comercial de un tramo pendiente.');
        } catch (DomainException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString('pendiente de autorización en ARCA', $message);
            self::assertStringContainsString('primero consultá su estado', $message);
            self::assertStringContainsString('flete de facturación', $message);
            self::assertStringContainsString('El flete de liquidación y su base sí se pueden cambiar', $message);
        }

        self::assertNull($legs->updated, 'No debe guardarse nada al rechazar.');
    }

    public function testAllowsChangingTheLiquidationOfAnAuthorizedLegWithEquivalentValues(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '0001-00000042', 'AUTORIZADO', '74123456789012'));
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido($estados),
            new UpdateLegCommercialLookupFake($this->storedCommercial()),
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
            55, 'Rosario', 'Córdoba', 1_000_000.0000, 900_000, 420, 3, 'ARS', 1.0, 'Otra nota', 950, 32, 1, 2,
        )));

        self::assertNotNull($legs->updated);
        self::assertSame(1_000_000.0, $legs->updated->invoice()->amount());
        self::assertSame(900_000.0, $legs->updated->liquidation()->amount());
        self::assertSame(420.0, $legs->updated->kilometers());
        self::assertSame('Otra nota', $legs->updated->notes());
        self::assertSame(950, $legs->updated->originDestinationCode());
    }

    public function testAllowsCommercialChangesWhenTheComprobanteWasRejected(): void
    {
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, null, null, 'RECHAZADO', null));
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido($estados),
            new UpdateLegCommercialLookupFake($this->storedCommercial()),
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, new AddTripLegCommand(
            55, 'Rosario', 'Córdoba', 1_500_000, 800_000, 320, 3, 'ARS', 1.0, 'Carga de soja', 947, 30, 1, 2,
        )));

        self::assertNotNull($legs->updated);
        self::assertSame(1_500_000.0, $legs->updated->invoice()->amount());
    }

    public function testKeepsTheStoredInvoiceWhenTheTripScreenDoesNotSendIt(): void
    {
        $legs = new UpdateLegRepositoryFake();
        $handler = new UpdateTripLeg(
            new UpdateLegTripRepositoryFake(Trip::EN_CURSO),
            $legs,
            new UpdateLegDirectoryFake(),
            new UpdateLegLocalityFake(),
            new UpdateLegUnitOfWorkFake(),
            new TramoComprometido(new InMemoryEstadoFacturacionDeViaje()),
            new UpdateLegCommercialLookupFake(new TripLegCommercialData(3, 'Rosario', 'Córdoba', 1, 2, null, null, 'USD', 1530.0, 2800.0)),
        );

        $handler->execute($this->actor(), new UpdateTripLegCommand(9, AddTripLegCommand::fromInput([
            'viaje_id' => 55, 'localidad_origen_id' => 1, 'localidad_destino_id' => 2, 'cliente_id' => 3,
            'moneda_liquidacion' => 'ARS', 'modo_liquidacion' => 'MONTO_ACORDADO', 'flete_liquidacion' => '750000',
        ])));

        self::assertSame(2800.0, $legs->updated?->invoice()->amount());
        self::assertSame('USD', $legs->updated->invoice()->currency());
        self::assertSame(1530.0, $legs->updated->invoice()->exchangeRate());
        self::assertSame(750_000.0, $legs->updated->liquidation()->amount());
    }

    private function storedCommercial(): TripLegCommercialData
    {
        return new TripLegCommercialData(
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
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.operar'], [10]);
    }
}

final class UpdateLegTripRepositoryFake implements OperationalTripRepository
{
    public Trip $trip;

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
    public function save(Trip $trip, int $actorUserId): void {}
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }
    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void {}
}

final class UpdateLegRepositoryFake implements TripLegRepository
{
    public ?TripLeg $updated = null;
    public int $legId = 0;
    public bool $belongs = true;
    public bool $annulled = false;
    public ?string $correctedReason = null;

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int { return 1; }
    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void
    {
        $this->legId = $legId;
        $this->updated = $leg;
    }
    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void
    {
        $this->legId = $legId;
        $this->updated = $leg;
        $this->correctedReason = $reason;
    }
    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool { return $this->belongs; }
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool { return $this->annulled; }
    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array { return []; }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return null; }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return []; }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool { return false; }
}

final class UpdateLegCommercialLookupFake implements TripLegCommercialLookup
{
    public function __construct(private readonly ?TripLegCommercialData $data = null)
    {
    }

    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData
    {
        return $this->data;
    }

    public function activeLegIds(int $companyId, int $tripId): array
    {
        return [];
    }
}

final class UpdateLegDirectoryFake implements TripDirectoryLookup
{
    public function customerExists(int $companyId, int $customerId): bool { return true; }
    public function loadUnitExists(int $companyId, int $loadUnitId): bool { return true; }
    public function addressBelongsToCustomer(int $companyId, int $customerId, int $addressId): bool { return true; }
    public function expenseCategoryExists(int $companyId, int $categoryId): bool { return true; }
    public function paymentMethodExists(int $companyId, int $paymentMethodId): bool { return true; }
    public function concept(int $companyId, int $conceptId): ?array { return null; }
    public function currencyExists(string $code): bool { return true; }
    public function exchangeRateFor(int $companyId, string $currency): ?float { return strtoupper(trim($currency)) === 'ARS' ? 1.0 : 1.0; }
}

final class UpdateLegLocalityFake implements TripLocalityLookup
{
    public function search(string $query, int $limit = 30): array { return []; }
    public function find(int $localityId): ?array { return ['id' => $localityId, 'name' => match ($localityId) { 1 => 'Rosario', 2 => 'Córdoba', default => 'Localidad ' . $localityId }, 'label' => 'Localidad QA']; }
    public function provinces(): array { return []; }
}

final class UpdateLegUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}
