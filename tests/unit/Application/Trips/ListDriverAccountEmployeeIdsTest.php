<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\ListDriverAccountEmployeeIds;
use App\Application\Trips\Port\DriverAccountReadModel;
use PHPUnit\Framework\TestCase;

final class ListDriverAccountEmployeeIdsTest extends TestCase
{
    private const PERMISSIONS = ['viajes.ver', 'viajes.liquidacion_chofer.ver'];

    public function testReturnsOnlyEmployeeIdsWithAccountInScopeAndUsesScopedBranches(): void
    {
        $readModel = new EmployeeIdsDriverAccountReadModelFake([5]);
        $useCase = new ListDriverAccountEmployeeIds($readModel);

        $ids = $useCase->execute(
            new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]),
            [5, 6, 6, 0, -2, 7],
        );

        self::assertSame([5], $ids);
        self::assertSame(1, $readModel->calls);
        self::assertSame([5, [10], [5, 6, 7]], $readModel->lastCall);

        $allBranches = new EmployeeIdsDriverAccountReadModelFake([8]);
        $ids = (new ListDriverAccountEmployeeIds($allBranches))->execute(
            new ActorContext(1, 5, false, true, [], self::PERMISSIONS, [10]),
            [8, 9],
        );
        self::assertSame([8], $ids);
        self::assertSame([5, null, [8, 9]], $allBranches->lastCall);
    }

    public function testDoesNotQueryWithoutPermissionSuperadminOrEmptyScope(): void
    {
        foreach ([
            [new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]), false],
            [new ActorContext(1, null, true, true, [], self::PERMISSIONS, []), false],
            [new ActorContext(1, 5, false, false, [], self::PERMISSIONS, []), true],
        ] as [$actor, $emptyScope]) {
            $readModel = new EmployeeIdsDriverAccountReadModelFake([5]);
            $useCase = new ListDriverAccountEmployeeIds($readModel);
            if ($emptyScope) {
                self::assertSame([], $useCase->execute($actor, [5]));
            } else {
                try {
                    $useCase->execute($actor, [5]);
                    self::fail('El actor sin permiso o sin empresa debía ser rechazado.');
                } catch (DomainException $exception) {
                    self::assertStringContainsString('permiso', $exception->getMessage());
                }
            }
            self::assertSame(0, $readModel->calls);
        }

        $emptyIds = new EmployeeIdsDriverAccountReadModelFake([5]);
        self::assertSame([], (new ListDriverAccountEmployeeIds($emptyIds))->execute(
            new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]),
            [],
        ));
        self::assertSame(0, $emptyIds->calls);
    }
}

final class EmployeeIdsDriverAccountReadModelFake implements DriverAccountReadModel
{
    public int $calls = 0;
    /** @var array{0:int,1:list<int>|null,2:list<int>}|null */
    public ?array $lastCall = null;

    /** @param list<int> $result */
    public function __construct(private readonly array $result)
    {
    }

    public function load(int $companyId, ?array $branchIds): array
    {
        throw new LogicException('No debe cargar cuentas completas.');
    }

    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array
    {
        $this->calls++;
        $this->lastCall = [$companyId, $branchIds, $employeeIds];

        return array_values(array_intersect($this->result, $employeeIds));
    }
}
