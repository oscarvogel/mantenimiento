<?php

declare(strict_types=1);

namespace Tests\Unit\Application\WorkOrders;

use App\Application\Identity\ActorContext;
use App\Application\WorkOrders\ChangeWorkOrderState;
use App\Application\WorkOrders\ChangeWorkOrderStateCommand;
use App\Application\WorkOrders\GeneratePreventiveWorkOrder;
use App\Application\WorkOrders\GeneratePreventiveWorkOrderCommand;
use App\Application\WorkOrders\OpenGomeriaWorkOrder;
use App\Application\WorkOrders\OpenGomeriaWorkOrderCommand;
use App\Application\WorkOrders\Port\Clock;
use App\Application\WorkOrders\Port\WorkOrderEquipmentDirectory;
use App\Application\WorkOrders\Port\WorkOrderNeumaticLinks;
use App\Application\WorkOrders\Port\WorkOrderNumberGenerator;
use App\Application\WorkOrders\Port\WorkOrderRepository;
use App\Application\WorkOrders\Port\WorkOrderServiceTypes;
use App\Application\WorkOrders\Port\WorkOrderTransaction;
use App\Application\WorkOrders\PreparePreventiveWorkOrderClosure;
use App\Application\WorkOrders\PreparePreventiveWorkOrderClosureCommand;
use App\Application\WorkOrders\StartWorkOrder;
use App\Application\WorkOrders\StartWorkOrderCommand;
use App\Application\WorkOrders\WorkOrderActorScope;
use App\Domain\WorkOrders\WorkOrder;
use App\Domain\WorkOrders\WorkOrderNumber;
use App\Domain\WorkOrders\WorkOrderStatus;
use App\Domain\WorkOrders\WorkOrderTask;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class WorkOrderUseCasesTest extends TestCase
{
    public function testGeneratesIssuedPreventiveOrderInsideTransaction(): void
    {
        $repository = new InMemoryWorkOrderRepository();
        $transaction = new ImmediateWorkOrderTransaction();
        $handler = new GeneratePreventiveWorkOrder(
            $repository,
            new FixedWorkOrderNumberGenerator(),
            $transaction,
            new FixedClock(),
        );

        $id = $handler->execute($this->actor(['ordenes.editar']), new GeneratePreventiveWorkOrderCommand(
            1,
            2,
            3,
            4,
            5,
            6,
            10,
            'ALTA',
            1100,
            null,
            [['catalog_task_id' => 9, 'description' => 'Realizar service preventivo', 'required' => true, 'sequence' => 1]],
        ));

        self::assertSame(77, $id);
        self::assertSame(WorkOrderStatus::ISSUED, $repository->order?->status());
        self::assertSame('OT-2026-000001', $repository->order?->number()->value());
        self::assertSame(5, $repository->order?->preventiveNoticeId());
        self::assertSame(1, $transaction->calls);
    }

    public function testGeneratesIssuedPreventiveOrderDirectlyFromPlanWithoutNotice(): void
    {
        $repository = new InMemoryWorkOrderRepository();
        $transaction = new ImmediateWorkOrderTransaction();
        $handler = new GeneratePreventiveWorkOrder(
            $repository,
            new FixedWorkOrderNumberGenerator(),
            $transaction,
            new FixedClock(),
        );

        $id = $handler->execute($this->actor(['ordenes.editar']), new GeneratePreventiveWorkOrderCommand(
            1,
            2,
            3,
            4,
            null,
            6,
            10,
            'MEDIA',
            1100,
            null,
            [['catalog_task_id' => 9, 'description' => 'Realizar service preventivo', 'required' => true, 'sequence' => 1]],
        ));

        self::assertSame(77, $id);
        self::assertSame(WorkOrderStatus::ISSUED, $repository->order?->status());
        self::assertSame(4, $repository->order?->planId());
        self::assertNull($repository->order?->preventiveNoticeId());
        self::assertSame(1, $transaction->calls);
    }

    public function testRejectsGenerationOutsideActorCompany(): void
    {
        $handler = new GeneratePreventiveWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
        );

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['ordenes.editar']), new GeneratePreventiveWorkOrderCommand(
            2, 2, 3, 4, 5, 6, 10, 'MEDIA', null, null,
            [['catalog_task_id' => null, 'description' => 'Inspección', 'required' => true, 'sequence' => 1]],
        ));
    }

    public function testStartsScopedIssuedOrder(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::ISSUED));
        $handler = new StartWorkOrder($repository, new ImmediateWorkOrderTransaction(), new FixedClock());

        $handler->execute($this->actor(['ordenes.editar']), new StartWorkOrderCommand(50, 1100, null));

        self::assertSame(WorkOrderStatus::IN_PROGRESS, $repository->order?->status());
        self::assertSame(1, $repository->saveCalls);
    }

    public function testPutsInProgressOrderOnHoldForParts(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::IN_PROGRESS));
        $transaction = new ImmediateWorkOrderTransaction();
        $handler = new ChangeWorkOrderState($repository, $transaction, new FixedClock());

        $handler->execute($this->actor(['ordenes.editar']), new ChangeWorkOrderStateCommand(
            50,
            'esperar_repuestos',
            'Esperando filtro de aceite',
        ));

        self::assertSame(WorkOrderStatus::WAITING_FOR_PARTS, $repository->order?->status());
        self::assertSame('Esperando filtro de aceite', $repository->order?->waitingReason());
        self::assertSame(1, $repository->saveCalls);
        self::assertSame(1, $transaction->calls);
    }

    public function testResumesOrderWaitingForParts(): void
    {
        $order = $this->persistedOrder(WorkOrderStatus::IN_PROGRESS);
        $order->putOnHold('Esperando filtro de aceite', new DateTimeImmutable('2026-08-08 09:30:00'), 10);
        $order->releaseStateChanges();
        $repository = new InMemoryWorkOrderRepository($order);
        $handler = new ChangeWorkOrderState($repository, new ImmediateWorkOrderTransaction(), new FixedClock());

        $handler->execute($this->actor(['ordenes.editar']), new ChangeWorkOrderStateCommand(50, 'reanudar'));

        self::assertSame(WorkOrderStatus::IN_PROGRESS, $repository->order?->status());
        self::assertNull($repository->order?->waitingReason());
    }

    public function testCancelsIssuedOrderWithReason(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::ISSUED));
        $handler = new ChangeWorkOrderState($repository, new ImmediateWorkOrderTransaction(), new FixedClock());

        $handler->execute($this->actor(['ordenes.editar']), new ChangeWorkOrderStateCommand(
            50,
            'cancelar',
            'Trabajo ya realizado previamente',
        ));

        self::assertSame(WorkOrderStatus::CANCELLED, $repository->order?->status());
        self::assertSame('Trabajo ya realizado previamente', $repository->order?->cancellationReason());
    }

    public function testCancelsInProgressOrderWithReason(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::IN_PROGRESS));
        $handler = new ChangeWorkOrderState($repository, new ImmediateWorkOrderTransaction(), new FixedClock());

        $handler->execute($this->actor(['ordenes.editar']), new ChangeWorkOrderStateCommand(
            50,
            'cancelar',
            'Orden duplicada',
        ));

        self::assertSame(WorkOrderStatus::CANCELLED, $repository->order?->status());
        self::assertSame('Orden duplicada', $repository->order?->cancellationReason());
        self::assertNull($repository->order?->completedAt());
        self::assertNull($repository->order?->outputKilometres());
        self::assertNull($repository->order?->outputHours());
    }

    public function testRejectsInvalidLifecycleTransition(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::ISSUED));
        $handler = new ChangeWorkOrderState($repository, new ImmediateWorkOrderTransaction(), new FixedClock());

        $this->expectException(DomainException::class);
        $handler->execute($this->actor(['ordenes.editar']), new ChangeWorkOrderStateCommand(50, 'reanudar'));
    }

    public function testPreparesClosureWithoutPersistingCrossContextEffects(): void
    {
        $repository = new InMemoryWorkOrderRepository($this->persistedOrder(WorkOrderStatus::IN_PROGRESS));
        $handler = new PreparePreventiveWorkOrderClosure($repository, new FixedClock());

        $prepared = $handler->execute(
            $this->actor(['ordenes.cerrar']),
            new PreparePreventiveWorkOrderClosureCommand(50, [70 => 'Se realizó el service preventivo completo.'], 1120, null),
        );

        self::assertSame(WorkOrderStatus::COMPLETED, $prepared->workOrder->status());
        self::assertSame(1120, $prepared->outputKilometres);
        self::assertSame(0, $repository->saveCalls, 'El coordinador externo debe persistir al final de su UoW.');
    }

    public function testOpensIssuedGomeriaOrderAndRecordsItsNeumaticLink(): void
    {
        $repository = new InMemoryWorkOrderRepository();
        $transaction = new ImmediateWorkOrderTransaction();
        $links = new InMemoryWorkOrderNeumaticLinks();
        $handler = new OpenGomeriaWorkOrder(
            $repository,
            new FixedWorkOrderNumberGenerator(),
            $transaction,
            new FixedClock(),
            $links,
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(),
        );

        $result = $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));

        self::assertSame(77, $result['id']);
        self::assertSame('OT-2026-000001', $result['number']);
        self::assertSame(WorkOrderStatus::ISSUED, $repository->order?->status());
        self::assertSame('GOMERIA', $repository->order?->origin());
        self::assertSame('MEDIA', $repository->order?->priority());
        self::assertSame(8, $repository->order?->serviceTypeId());
        self::assertSame(150_000, $repository->order?->inputKilometres());
        self::assertSame('Pinchadura en ruta', $repository->order?->diagnosis());
        self::assertSame([['1', '77', '44', 'Pinchadura en ruta', '10']], $links->rows);
        self::assertSame(1, $transaction->calls);
    }

    public function testRejectsGomeriaOrderWithoutTheServiceTypeInTheCatalog(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(null),
            new FixedWorkOrderEquipmentDirectory(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Falta el tipo de servicio Gomería en el catálogo.');

        $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    public function testGomeriaOrderRejectsAnActorFromAnotherCompany(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El neumático no pertenece a la empresa activa.');

        $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            2,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    public function testGomeriaOrderRejectsAnActorWithoutTheRequiredPermission(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No tenés permiso para abrir una orden de gomería.');

        $handler->execute($this->actor(['neumaticos.ver']), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    public function testGomeriaOrderRejectsABranchOutsideTheActorScope(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('La sucursal no pertenece al alcance autorizado.');

        $handler->execute($this->actor(['neumaticos.operar'], false, [3]), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    public function testTheGomeriaOrderTakesTheEquipmentBranchNotTheTireBranch(): void
    {
        $repository = new InMemoryWorkOrderRepository();
        $handler = new OpenGomeriaWorkOrder(
            $repository,
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(branchId: 2),
        );

        $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            1,
            1,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));

        self::assertSame(2, $repository->order?->branchId(), 'La OT sigue al equipo, no al neumático.');
    }

    public function testTheGomeriaOrderRejectsAnEquipmentOfAnotherCompany(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(companyId: 2),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El equipo no pertenece a la empresa activa.');

        $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    public function testTheGomeriaOrderRejectsAnUnknownEquipment(): void
    {
        $handler = new OpenGomeriaWorkOrder(
            new InMemoryWorkOrderRepository(),
            new FixedWorkOrderNumberGenerator(),
            new ImmediateWorkOrderTransaction(),
            new FixedClock(),
            new InMemoryWorkOrderNeumaticLinks(),
            new FixedWorkOrderServiceTypes(8),
            new FixedWorkOrderEquipmentDirectory(companyId: 0),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El equipo no existe o no está autorizado.');

        $handler->execute($this->actor(['neumaticos.operar']), new OpenGomeriaWorkOrderCommand(
            1,
            2,
            3,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-08-08 10:00:00'),
        ));
    }

    private function actor(array $permissions, bool $allBranches = true, array $branchIds = []): ActorContext
    {
        return new ActorContext(10, 1, false, $allBranches, ['Administrador'], $permissions, $branchIds);
    }

    private function persistedOrder(WorkOrderStatus $status): WorkOrder
    {
        return WorkOrder::reconstitute(
            50,
            WorkOrderNumber::fromSequence(2026, 1),
            1,
            2,
            3,
            'PREVENTIVO_VENCIDO',
            4,
            5,
            6,
            'MEDIA',
            10,
            new DateTimeImmutable('2026-08-08 08:00:00'),
            $status === WorkOrderStatus::IN_PROGRESS ? new DateTimeImmutable('2026-08-08 09:00:00') : null,
            null,
            1100,
            null,
            null,
            null,
            $status,
            null,
            null,
            [WorkOrderTask::reconstitute(70, 9, 'Realizar service preventivo', true, 1, 'PENDIENTE', null, null, null, null, null)],
        );
    }
}

final class InMemoryWorkOrderRepository implements WorkOrderRepository
{
    public int $saveCalls = 0;

    public function __construct(public ?WorkOrder $order = null)
    {
    }

    public function add(WorkOrder $workOrder, int $actorUserId): int
    {
        $this->order = $workOrder;
        return 77;
    }

    public function findScopedForUpdate(int $workOrderId, WorkOrderActorScope $scope): ?WorkOrder
    {
        return $this->order;
    }

    public function save(WorkOrder $workOrder, int $actorUserId): void
    {
        $this->order = $workOrder;
        $this->saveCalls++;
    }
}

final class ImmediateWorkOrderTransaction implements WorkOrderTransaction
{
    public int $calls = 0;

    public function run(callable $operation): mixed
    {
        $this->calls++;
        return $operation();
    }
}

final class FixedClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-08-08 10:00:00');
    }
}

final class FixedWorkOrderNumberGenerator implements WorkOrderNumberGenerator
{
    public function next(int $companyId, int $year): WorkOrderNumber
    {
        return WorkOrderNumber::fromSequence($year, 1);
    }
}

final class FixedWorkOrderServiceTypes implements WorkOrderServiceTypes
{
    public function __construct(private readonly ?int $id)
    {
    }

    public function activeIdByCode(int $companyId, string $code): ?int
    {
        return $code === 'GOMERIA' ? $this->id : null;
    }
}

final class FixedWorkOrderEquipmentDirectory implements WorkOrderEquipmentDirectory
{
    public function __construct(
        private readonly int $companyId = 1,
        private readonly int $branchId = 2,
    ) {
    }

    public function find(int $equipmentId): ?array
    {
        if ($this->companyId === 0) {
            return null;
        }

        return ['companyId' => $this->companyId, 'branchId' => $this->branchId];
    }
}

final class InMemoryWorkOrderNeumaticLinks implements WorkOrderNeumaticLinks
{
    /** @var list<array{0:string,1:string,2:string,3:string,4:string}> */
    public array $rows = [];

    public function record(int $companyId, int $workOrderId, int $neumaticId, string $reason, int $actorUserId): void
    {
        $this->rows[] = [(string) $companyId, (string) $workOrderId, (string) $neumaticId, $reason, (string) $actorUserId];
    }
}
