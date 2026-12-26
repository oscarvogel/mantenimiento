<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetTripDetail;
use App\Application\Trips\Port\TripDetailReadModel;
use PHPUnit\Framework\TestCase;

final class GetTripDetailTest extends TestCase
{
    public function testLoadsTripAndItsHistoryOnlyWithinActorCompanyAndBranches(): void
    {
        $readModel = new class implements TripDetailReadModel {
            public array $query = [];

            public function find(int $companyId, ?array $branchIds, int $tripId): ?array
            {
                $this->query = [$companyId, $branchIds, $tripId];

                return ['trip' => ['id' => $tripId], 'segments' => [], 'fuel' => [], 'expenses' => []];
            }
        };
        $actor = new ActorContext(12, 7, false, false, [], ['viajes.ver'], [3, 5]);

        $detail = (new GetTripDetail($readModel))->execute($actor, 42);

        self::assertSame([7, [3, 5], 42], $readModel->query);
        self::assertSame(['id' => 42], $detail['trip']);
    }

    public function testCustomerBillingOnlyTravelsWithTheEconomicsPermission(): void
    {
        $readModel = new class implements TripDetailReadModel {
            public function find(int $companyId, ?array $branchIds, int $tripId): ?array
            {
                return [
                    'trip' => ['id' => $tripId],
                    'segments' => [['item' => 1, 'toneladas' => 30, 'precio' => 7654321, 'importe' => 7654321, 'importe_inicial' => 7654321, 'porcentaje_facturacion' => 7654321, 'cobrado' => 1]],
                    'fuel' => [['importe' => 500]],
                    'accountSegments' => [['numero_comprobante' => 9, 'importe' => 7654321]],
                ];
            }
        };
        $run = static fn (array $permissions): array => (new GetTripDetail($readModel))
            ->execute(new ActorContext(12, 7, false, false, [], $permissions, [3]), 42);

        $sin = $run(['viajes.ver', 'viajes.operar', 'viajes.liquidar']);
        self::assertFalse($sin['canViewInvoiceAmounts']);
        self::assertSame([['item' => 1, 'toneladas' => 30]], $sin['segments']);
        self::assertArrayNotHasKey('accountSegments', $sin);
        self::assertSame([['importe' => 500]], $sin['fuel']);
        self::assertStringNotContainsString('7654321', json_encode($sin, JSON_THROW_ON_ERROR));

        $con = $run(['viajes.ver', 'viajes.economico.ver']);
        self::assertTrue($con['canViewInvoiceAmounts']);
        self::assertSame(7654321, $con['segments'][0]['importe']);
        self::assertCount(1, $con['accountSegments']);
    }

    public function testRejectsTripOutsideActorScopeAsNotFound(): void
    {
        $readModel = new class implements TripDetailReadModel {
            public function find(int $companyId, ?array $branchIds, int $tripId): ?array
            {
                return null;
            }
        };
        $actor = new ActorContext(12, 7, false, false, [], ['viajes.ver'], [3]);

        $this->expectException(DomainException::class);
        (new GetTripDetail($readModel))->execute($actor, 42);
    }

    public function testRejectsActorWithoutTripPermission(): void
    {
        $readModel = new class implements TripDetailReadModel {
            public function find(int $companyId, ?array $branchIds, int $tripId): ?array
            {
                self::fail('No debe consultar viajes sin permiso.');
            }
        };
        $actor = new ActorContext(12, 7, false, false, [], [], [3]);

        $this->expectException(DomainException::class);
        (new GetTripDetail($readModel))->execute($actor, 42);
    }
}
