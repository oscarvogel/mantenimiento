<?php

declare(strict_types=1);

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\Port\EstadoFacturacionDeViaje;
use App\Application\Identity\ActorContext;
use App\Application\Trips\AddTripLegCommand;
use App\Application\Trips\CorrectTripLeg;
use App\Application\Trips\CorrectTripLegCommand;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripDirectoryLookup;
use App\Application\Trips\Port\TripLegFormalizedChargeLookup;
use App\Application\Trips\Port\TripLegRepository;
use App\Application\Trips\Port\TripLocalityLookup;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripSettlementPayment;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;

require_once __DIR__ . '/TripCommercialForecastSpy.php';

final class CorrectTripLegTest extends TestCase
{
    public function testCorrectsAFinalizedLegWithReasonAndReconcilesTheForecast(): void
    {
        $trips = new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO);
        $legs = new CorrectionTripLegLegRepositoryFake();
        $forecast = new TripCommercialForecastSpy();
        $useCase = $this->useCase($trips, $legs, $forecast);

        $useCase->execute($this->actor(), $this->command(
            reason: 'Error en la moneda del flete',
            invoiceAmount: 4_970,
            currency: 'BRL',
            rate: 290.0,
            liquidationAmount: 800_000,
        ));

        self::assertNotNull($legs->corrected);
        self::assertSame(9, $legs->correctedLegId);
        self::assertSame('BRL', $legs->corrected->invoice()->currency());
        self::assertSame(4_970.0, $legs->corrected->invoice()->amount());
        self::assertSame(1_441_300.0, $legs->corrected->invoice()->amountArs());
        self::assertSame('Error en la moneda del flete', $legs->correctedReason);
        self::assertSame([['leg', 5, 9]], $forecast->notices);
        self::assertSame(0, $trips->plannedReturnUpdates, 'La corrección no cambia el regreso planificado.');
        self::assertSame(0, $trips->saves, 'La corrección no guarda ni cambia el estado del viaje.');
        self::assertSame(0, $legs->updates, 'No debe pasar por la edición normal.');
    }

    public function testRunsInsideTheTripsTransaction(): void
    {
        $unitOfWork = new CorrectionTripLegUnitOfWorkFake();
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), new CorrectionTripLegLegRepositoryFake(), unitOfWork: $unitOfWork);

        $useCase->execute($this->actor(), $this->command(reason: 'Corrijo el importe del flete'));

        self::assertSame(1, $unitOfWork->calls);
    }

    public function testRejectsMissingOrShortReasonAndChangesNothing(): void
    {
        foreach (['', '   ', 'abc', str_repeat('x', 256)] as $reason) {
            $legs = new CorrectionTripLegLegRepositoryFake();
            $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs);

            try {
                $useCase->execute($this->actor(), $this->command(reason: $reason));
                self::fail('El motivo inválido debe rechazarse.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('motivo', $exception->getMessage());
            }
            self::assertNull($legs->corrected);
            self::assertSame(0, $legs->updates);
        }
    }

    public function testRejectsTripsThatAreNotFinalized(): void
    {
        foreach ([Trip::PLANIFICADO, Trip::EN_CURSO, Trip::CANCELADO] as $status) {
            $legs = new CorrectionTripLegLegRepositoryFake();
            $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake($status), $legs);

            try {
                $useCase->execute($this->actor(), $this->command(reason: 'Intento sobre viaje abierto'));
                self::fail('Solo se corrigen tramos de viajes finalizados.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('viaje finalizado', $exception->getMessage());
            }
            self::assertNull($legs->corrected);
        }
    }

    public function testRequiresTheTripsOperationPermission(): void
    {
        $legs = new CorrectionTripLegLegRepositoryFake();
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');
        try {
            $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]), $this->command(reason: 'Sin permiso de operar'));
        } finally {
            self::assertNull($legs->corrected);
        }
    }

    public function testRejectsAnAnnulledLeg(): void
    {
        $legs = new CorrectionTripLegLegRepositoryFake();
        $legs->annulled = true;
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anulado');
        try {
            $useCase->execute($this->actor(), $this->command(reason: 'Corrijo un tramo anulado'));
        } finally {
            self::assertNull($legs->corrected);
        }
    }

    public function testRejectsALegLinkedToABillingComprobante(): void
    {
        $legs = new CorrectionTripLegLegRepositoryFake();
        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(9, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs, estadoFacturacion: $estados);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('vinculado a un comprobante de facturación');
        try {
            $useCase->execute($this->actor(), $this->command(reason: 'Corrijo un tramo facturado'));
        } finally {
            self::assertNull($legs->corrected);
        }
    }

    public function testRejectsATripWithAPaidDriverSettlement(): void
    {
        $legs = new CorrectionTripLegLegRepositoryFake();
        $payments = new CorrectionTripLegSettlementPaymentsFake(['id' => 7]);
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs, payments: $payments);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('liquidación del chofer');
        try {
            $useCase->execute($this->actor(), $this->command(reason: 'Corrijo con liquidación pagada'));
        } finally {
            self::assertNull($legs->corrected);
        }
    }

    public function testRejectsALegWithAFormalizedCustomerAccountCharge(): void
    {
        $legs = new CorrectionTripLegLegRepositoryFake();
        $charges = new CorrectionTripLegFormalizedChargesFake(true);
        $useCase = $this->useCase(new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO), $legs, formalizedCharges: $charges);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('cargo formalizado');
        try {
            $useCase->execute($this->actor(), $this->command(reason: 'Corrijo con cargo formalizado'));
        } finally {
            self::assertNull($legs->corrected);
        }
    }

    public function testValidatesTheLegScopeLikeTheNormalEdit(): void
    {
        $trips = new CorrectionTripLegTripRepositoryFake(Trip::FINALIZADO);
        $useCase = $this->useCase($trips, new CorrectionTripLegLegRepositoryFake());
        $command = $this->command(reason: 'Corrijo el flete del tramo');

        $useCase->execute($this->actor(), $command);

        self::assertSame([5, [10], 55], $trips->query);
    }

    private function useCase(
        CorrectionTripLegTripRepositoryFake $trips,
        CorrectionTripLegLegRepositoryFake $legs,
        ?TripCommercialForecastSpy $forecast = null,
        ?EstadoFacturacionDeViaje $estadoFacturacion = null,
        ?CorrectionTripLegSettlementPaymentsFake $payments = null,
        ?CorrectionTripLegFormalizedChargesFake $formalizedCharges = null,
        ?CorrectionTripLegUnitOfWorkFake $unitOfWork = null,
    ): CorrectTripLeg {
        return new CorrectTripLeg(
            $trips,
            $legs,
            new CorrectionTripLegDirectoryFake(),
            new CorrectionTripLegLocalityFake(),
            $unitOfWork ?? new CorrectionTripLegUnitOfWorkFake(),
            $estadoFacturacion ?? new InMemoryEstadoFacturacionDeViaje(),
            $payments ?? new CorrectionTripLegSettlementPaymentsFake(),
            $formalizedCharges ?? new CorrectionTripLegFormalizedChargesFake(false),
            $forecast,
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]);
    }

    private function command(
        string $reason = 'Error en la carga del tramo',
        ?float $invoiceAmount = 1_000_000,
        string $currency = 'ARS',
        float $rate = 1.0,
        ?float $liquidationAmount = 800_000,
    ): CorrectTripLegCommand {
        return new CorrectTripLegCommand(9, new AddTripLegCommand(
            55,
            'Rosario',
            'Córdoba',
            $invoiceAmount,
            $liquidationAmount,
            320,
            3,
            $currency,
            $rate,
            'Carga de soja',
            947,
            30,
            1,
            2,
        ), $reason);
    }
}

final class CorrectionTripLegTripRepositoryFake implements OperationalTripRepository
{
    public array $query = [];
    public int $plannedReturnUpdates = 0;
    public int $saves = 0;

    public function __construct(private readonly string $status)
    {
    }

    public function nextNumber(int $companyId): int { return 1; }
    public function add(Trip $trip, int $actorUserId): int { return 1; }

    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip
    {
        $this->query = [$companyId, $branchIds, $tripId];

        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            $this->status,
            new DateTimeImmutable('2026-10-20 08:00:00'),
            new DateTimeImmutable('2026-10-21 18:00:00'),
            new DateTimeImmutable('2026-10-20 08:00:00'),
            $this->status === Trip::FINALIZADO ? new DateTimeImmutable('2026-10-21 18:00:00') : null,
            145_300,
            $this->status === Trip::FINALIZADO ? 145_620 : null,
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

    public function save(Trip $trip, int $actorUserId): void { $this->saves++; }
    public function updateDetails(Trip $trip, int $actorUserId): void {}
    public function updateDriverPercentage(int $companyId, int $tripId, int $employeeId, float $percentage, int $actorUserId): void {}
    public function conflicts(int $companyId, array $equipmentIds, array $employeeIds, DateTimeImmutable $from, ?DateTimeImmutable $to, ?int $excludeTripId = null): array { return []; }

    public function updatePlannedReturn(int $companyId, int $tripId, ?DateTimeImmutable $returnAt, int $actorUserId): void
    {
        $this->plannedReturnUpdates++;
    }
}

final class CorrectionTripLegLegRepositoryFake implements TripLegRepository
{
    public ?TripLeg $corrected = null;
    public int $correctedLegId = 0;
    public ?string $correctedReason = null;
    public int $updates = 0;
    public bool $belongs = true;
    public bool $annulled = false;

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int { return 1; }

    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void
    {
        $this->updates++;
    }

    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void
    {
        $this->corrected = $leg;
        $this->correctedLegId = $legId;
        $this->correctedReason = $reason;
    }

    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool { return $this->belongs; }
    public function isAnnulled(int $companyId, int $tripId, int $legId): bool { return $this->annulled; }
    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array { return []; }
    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable { return null; }
    public function ordersWithMissingEndDate(int $companyId, int $tripId): array { return []; }
    public function completeEndDate(int $companyId, int $branchId, int $tripId, int $legId, DateTimeImmutable $endDate, int $actorUserId, string $reason): bool { return false; }
}

final class CorrectionTripLegDirectoryFake implements TripDirectoryLookup
{
    public function customerExists(int $companyId, int $customerId): bool { return true; }
    public function loadUnitExists(int $companyId, int $loadUnitId): bool { return true; }
    public function addressBelongsToCustomer(int $companyId, int $customerId, int $addressId): bool { return true; }
    public function expenseCategoryExists(int $companyId, int $categoryId): bool { return true; }
    public function paymentMethodExists(int $companyId, int $paymentMethodId): bool { return true; }
    public function concept(int $companyId, int $conceptId): ?array { return null; }
    public function currencyExists(string $code): bool { return in_array(strtoupper(trim($code)), ['ARS', 'BRL', 'USD', 'EUR'], true); }
    public function exchangeRateFor(int $companyId, string $currency): ?float { return 1.0; }
}

final class CorrectionTripLegLocalityFake implements TripLocalityLookup
{
    public function search(string $query, int $limit = 30): array { return []; }
    public function find(int $localityId): ?array
    {
        return ['id' => $localityId, 'name' => match ($localityId) { 1 => 'Rosario', 2 => 'Córdoba', default => 'Localidad ' . $localityId }, 'label' => 'Localidad QA'];
    }
    public function provinces(): array { return []; }
}

final class CorrectionTripLegUnitOfWorkFake implements TripsUnitOfWork
{
    public int $calls = 0;

    public function transactional(callable $operation): mixed
    {
        $this->calls++;

        return $operation();
    }
}

final class CorrectionTripLegSettlementPaymentsFake implements TripSettlementPaymentRepository
{
    /** @param array<string,mixed>|null $active */
    public function __construct(private readonly ?array $active = null)
    {
    }

    public function activeForTrip(int $companyId, int $tripId): ?array { return $this->active; }
    public function add(int $tripId, int $companyId, int $branchId, TripSettlementPayment $payment, int $actorUserId): int { return 1; }
    public function void(int $paymentId, int $companyId, int $actorUserId, string $reason): bool { return true; }
}

final class CorrectionTripLegFormalizedChargesFake implements TripLegFormalizedChargeLookup
{
    public function __construct(private readonly bool $active)
    {
    }

    public function hasActiveCharge(int $companyId, int $legId): bool { return $this->active; }
}
