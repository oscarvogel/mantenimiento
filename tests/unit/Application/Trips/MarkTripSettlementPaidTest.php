<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\MarkTripSettlementPaid;
use App\Application\Trips\MarkTripSettlementPaidCommand;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Application\Trips\Port\OperationalTripRepository;
use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Application\Trips\Port\TripsUnitOfWork;
use App\Application\Trips\VoidTripSettlementPayment;
use App\Domain\Trips\Trip;
use App\Domain\Trips\TripAssignment;
use App\Domain\Trips\TripSettlementPayment;
use App\Domain\Trips\TripStop;
use PHPUnit\Framework\TestCase;

final class MarkTripSettlementPaidTest extends TestCase
{
    public function testMarksTheSettlementPaidWithTheAgreedBreakdown(): void
    {
        $trips = new SettlementTripRepositoryFake($this->trip());
        $payments = new SettlementPaymentRepositoryFake();
        $useCase = new MarkTripSettlementPaid(
            $trips,
            new GetOperationalTrip(new SettlementDetailReadModelFake($this->detail())),
            $payments,
            new SettlementUnitOfWorkFake(),
        );

        $id = $useCase->execute($this->actor(), new MarkTripSettlementPaidCommand(55, new DateTimeImmutable('2026-12-03'), 3, 'R-1', 'Pagado en mano'));

        self::assertSame(1, $id);
        self::assertSame([5, [10], 55], $trips->query);
        self::assertCount(1, $payments->added);
        $payment = $payments->added[0];
        self::assertSame(9, $payment->employeeId());
        self::assertSame(714_000.0, $payment->commission());
        self::assertSame(20_000.0, $payment->otherEarnings());
        self::assertSame(15_000.0, $payment->driverExpenses());
        self::assertSame(10_000.0, $payment->advances());
        self::assertSame(65_000.0, $payment->cash());
        self::assertSame(674_000.0, $payment->total());
        self::assertSame(3, $payment->paymentMethodId());
        self::assertSame('R-1', $payment->receipt());
        self::assertSame(1, $payments->actorUserId);
    }

    public function testOnlyFinalizedTripsCanBePaid(): void
    {
        $payments = new SettlementPaymentRepositoryFake();
        $useCase = new MarkTripSettlementPaid(
            new SettlementTripRepositoryFake($this->trip(Trip::EN_CURSO)),
            new GetOperationalTrip(new SettlementDetailReadModelFake($this->detail())),
            $payments,
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('viaje finalizado');

        try {
            $useCase->execute($this->actor(), new MarkTripSettlementPaidCommand(55));
        } finally {
            self::assertSame([], $payments->added);
        }
    }

    public function testAnAlreadyPaidSettlementCannotBePaidTwice(): void
    {
        $payments = new SettlementPaymentRepositoryFake(['id' => 7]);
        $useCase = new MarkTripSettlementPaid(
            new SettlementTripRepositoryFake($this->trip()),
            new GetOperationalTrip(new SettlementDetailReadModelFake($this->detail())),
            $payments,
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ya está marcada como pagada');

        $useCase->execute($this->actor(), new MarkTripSettlementPaidCommand(55));
    }

    public function testSeveralDriversCannotBePaid(): void
    {
        $detail = $this->detail(['assignments' => [
            ['rol' => 'TRACTOR', 'label' => 'AA111AA · T01'],
            ['rol' => 'CHOFER', 'empleado_id' => 9, 'porcentaje_liquidacion' => 14.0, 'label' => 'Pérez, Juan'],
            ['rol' => 'CHOFER', 'empleado_id' => 10, 'porcentaje_liquidacion' => 14.0, 'label' => 'Gómez, Ana'],
        ]]);
        $useCase = new MarkTripSettlementPaid(
            new SettlementTripRepositoryFake($this->trip()),
            new GetOperationalTrip(new SettlementDetailReadModelFake($detail)),
            new SettlementPaymentRepositoryFake(),
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('chofer responsable');

        $useCase->execute($this->actor(), new MarkTripSettlementPaidCommand(55));
    }

    public function testRequiresThePaymentPermission(): void
    {
        $useCase = new MarkTripSettlementPaid(
            new SettlementTripRepositoryFake($this->trip()),
            new GetOperationalTrip(new SettlementDetailReadModelFake($this->detail())),
            new SettlementPaymentRepositoryFake(),
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');

        $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]), new MarkTripSettlementPaidCommand(55));
    }

    public function testVoidRequiresAReason(): void
    {
        $useCase = new VoidTripSettlementPayment(
            new SettlementTripRepositoryFake($this->trip()),
            new SettlementPaymentRepositoryFake(['id' => 7]),
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('motivo');

        $useCase->execute($this->actor(), 55, '   ');
    }

    public function testVoidAnnullsTheActivePaymentWithItsReason(): void
    {
        $payments = new SettlementPaymentRepositoryFake(['id' => 7]);
        $useCase = new VoidTripSettlementPayment(
            new SettlementTripRepositoryFake($this->trip()),
            $payments,
            new SettlementUnitOfWorkFake(),
        );

        $useCase->execute($this->actor(), 55, 'Se marcó por error');

        self::assertTrue($payments->voided);
        self::assertSame(7, $payments->voidedId);
        self::assertSame('Se marcó por error', $payments->voidReason);
        self::assertSame(1, $payments->actorUserId);
    }

    public function testVoidWithoutAnActivePaymentIsRejected(): void
    {
        $useCase = new VoidTripSettlementPayment(
            new SettlementTripRepositoryFake($this->trip()),
            new SettlementPaymentRepositoryFake(),
            new SettlementUnitOfWorkFake(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no está marcada como pagada');

        $useCase->execute($this->actor(), 55, 'Se marcó por error');
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.liquidar'], [10]);
    }

    private function trip(string $status = Trip::FINALIZADO): Trip
    {
        $departure = new DateTimeImmutable('2026-11-01');
        $return = $status === Trip::FINALIZADO ? new DateTimeImmutable('2026-11-05') : null;

        return Trip::reconstitute(
            55,
            5,
            10,
            42,
            $status,
            $departure,
            $return,
            $departure,
            $return,
            1_000,
            $return === null ? null : 2_000,
            [
                new TripAssignment(TripAssignment::TRACTOR, 7, $departure),
                new TripAssignment(TripAssignment::CHOFER, 9, $departure),
            ],
            [
                new TripStop(1, TripStop::CARGA, 'Rosario'),
                new TripStop(2, TripStop::DESCARGA, 'Córdoba'),
            ],
            '',
        );
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function detail(array $overrides = []): array
    {
        return array_replace([
            'company' => ['name' => 'Transporte Mariela'],
            'company_default_percentage' => null,
            'trip' => [
                'id' => 55,
                'numero' => 42,
                'estado' => Trip::FINALIZADO,
                'estado_label' => 'Finalizado',
                'sucursal' => 'Argentina',
                'fecha_salida_real' => '2026-11-01',
                'fecha_regreso_real' => '2026-11-05',
                'km_salida' => 1_000,
                'km_regreso' => 2_000,
                'observaciones' => 'Nota interna',
            ],
            'assignments' => [
                ['rol' => 'TRACTOR', 'label' => 'AA111AA · T01'],
                ['rol' => 'CHOFER', 'empleado_id' => 9, 'porcentaje_liquidacion' => 14.0, 'label' => 'Pérez, Juan'],
            ],
            'legs' => [$this->leg(1, 6_000_000, 5_100_000)],
            'fuel' => [['importe_ars' => 400_000.0, 'litros' => 300.0, 'kilometraje' => null, 'tramo_id' => 1]],
            'expenses' => [
                ['fecha' => '2026-11-02', 'importe' => 15_000.0, 'moneda' => 'ARS', 'importe_ars' => 15_000.0, 'pagado_por' => 'CHOFER', 'categoria' => 'Peaje', 'comprobante' => 'T-1', 'tramo_id' => null],
                ['fecha' => '2026-11-02', 'importe' => 30_000.0, 'moneda' => 'ARS', 'importe_ars' => 30_000.0, 'pagado_por' => 'CAJA', 'categoria' => 'Comida', 'comprobante' => null, 'tramo_id' => null],
                ['fecha' => '2026-11-03', 'importe' => 80_000.0, 'moneda' => 'ARS', 'importe_ars' => 80_000.0, 'pagado_por' => 'EMPRESA', 'categoria' => 'Gomería', 'comprobante' => 'F-9', 'tramo_id' => null],
            ],
            'cashMovements' => [
                ['fecha' => '2026-11-01', 'tipo' => 'ANTICIPO', 'importe' => 100_000.0, 'moneda' => 'ARS', 'importe_ars' => 100_000.0],
                ['fecha' => '2026-11-02', 'tipo' => 'RETIRO', 'importe' => 10_000.0, 'moneda' => 'ARS', 'importe_ars' => 10_000.0],
                ['fecha' => '2026-11-05', 'tipo' => 'DEVOLUCION', 'importe' => 5_000.0, 'moneda' => 'ARS', 'importe_ars' => 5_000.0],
            ],
            'otherEarnings' => [
                ['empleado_id' => 9, 'fecha' => '2026-11-02', 'concepto' => 'Estadía', 'importe' => 20_000.0, 'moneda' => 'ARS', 'importe_ars' => 20_000.0],
            ],
            'settlement_payment' => null,
            'canMarkSettlementPaid' => true,
            'canVoidSettlementPayment' => false,
        ], $overrides);
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function leg(int $order, float $invoiceArs, float $liquidationArs, array $extra = []): array
    {
        return array_replace([
            'id' => $order,
            'orden' => $order,
            'origen' => 'Rosario',
            'destino' => 'Córdoba',
            'cliente' => 'Cliente Sur',
            'moneda' => 'ARS',
            'cotizacion' => 1.0,
            'flete_facturacion' => $invoiceArs,
            'flete_facturacion_ars' => $invoiceArs,
            'moneda_liquidacion' => 'ARS',
            'cotizacion_liquidacion' => 1.0,
            'flete_liquidacion' => $liquidationArs,
            'flete_liquidacion_ars' => $liquidationArs,
            'modo_liquidacion' => 'MONTO_ACORDADO',
            'toneladas_liquidacion' => null,
            'precio_unitario_liquidacion' => null,
        ], $extra);
    }
}

final class SettlementTripRepositoryFake implements OperationalTripRepository
{
    public array $query = [];

    public function __construct(private ?Trip $trip)
    {
    }

    public function nextNumber(int $companyId): int
    {
        return 1;
    }

    public function add(Trip $trip, int $actorUserId): int
    {
        return 0;
    }

    public function findForUpdate(int $companyId, ?array $branchIds, int $tripId): ?Trip
    {
        $this->query = [$companyId, $branchIds, $tripId];

        return $this->trip;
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
}

final class SettlementPaymentRepositoryFake implements TripSettlementPaymentRepository
{
    /** @var list<TripSettlementPayment> */
    public array $added = [];

    public bool $voided = false;

    public ?int $voidedId = null;

    public ?string $voidReason = null;

    public ?int $actorUserId = null;

    /** @param array<string,mixed>|null $active */
    public function __construct(private ?array $active = null)
    {
    }

    public function activeForTrip(int $companyId, int $tripId): ?array
    {
        return $this->active;
    }

    public function add(int $tripId, int $companyId, int $branchId, TripSettlementPayment $payment, int $actorUserId): int
    {
        $this->added[] = $payment;
        $this->actorUserId = $actorUserId;

        return 1;
    }

    public function void(int $paymentId, int $companyId, int $actorUserId, string $reason): bool
    {
        $this->voided = true;
        $this->voidedId = $paymentId;
        $this->voidReason = $reason;
        $this->actorUserId = $actorUserId;

        return true;
    }
}

final class SettlementUnitOfWorkFake implements TripsUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}

final class SettlementDetailReadModelFake implements OperationalTripReadModel
{
    /** @param array<string,mixed> $detail */
    public function __construct(private array $detail)
    {
    }

    public function branches(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array
    {
        return ['items' => [], 'total' => 0];
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        return $this->detail;
    }

    public function equipmentOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function driverOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }
}
