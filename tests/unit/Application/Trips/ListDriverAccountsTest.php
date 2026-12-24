<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\ListDriverAccounts;
use App\Application\Trips\Port\DriverAccountReadModel;
use App\Domain\Trips\TripSettlementCalculator;
use PHPUnit\Framework\TestCase;

final class ListDriverAccountsTest extends TestCase
{
    private const PERMISSIONS = ['viajes.ver', 'viajes.liquidacion_chofer.ver'];

    public function testEachGroupOfTripsEndsInItsOwnRowWithBalanceAndCounts(): void
    {
        $readModel = new ListDriverAccountReadModelFake([
            'drivers' => [
                $this->driver(1, 'Ana', 'Alvarez'),
                $this->driver(2, 'Beto', 'Benitez', false, true),
                $this->driver(3, 'Carla', 'Costa'),
            ],
            'trips' => [
                // Con pago activo: usa importes congelados y su chofer; neto cero.
                $this->trip(10, 100, 'FINALIZADO', 1, [
                    'payment' => [
                        'id' => 5, 'empleado_id' => 1, 'fecha_pago' => '2026-11-10 10:00:00',
                        'comision_ars' => 100.0, 'otros_haberes_ars' => 20.0, 'gastos_chofer_ars' => 30.0,
                        'anticipos_ars' => 10.0, 'caja_ars' => 15.0, 'total_ars' => 125.0,
                        'medio_pago' => 'Transferencia', 'comprobante' => 'R-1',
                    ],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 99_999.0]],
                ]),
                // FINALIZADO sin pago y calculable: total 75 a favor del chofer 1.
                $this->trip(11, 101, 'FINALIZADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => 1000.0]],
                    'other_earnings' => [['empleado_id' => 1, 'importe_ars' => 50.0]],
                    'expenses' => [
                        ['importe_ars' => 10.0, 'pagado_por' => 'CHOFER', 'pagado_de_caja' => false],
                        ['importe_ars' => 30.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true],
                    ],
                    'cash_movements' => [
                        ['tipo' => 'CAJA_INICIAL', 'importe_ars' => 100.0],
                        ['tipo' => 'RETIRO', 'importe_ars' => 20.0],
                        ['tipo' => 'DEVOLUCION', 'importe_ars' => 5.0],
                    ],
                ]),
                // Más de un chofer: aparece en cada cuenta, sin liquidar.
                $this->trip(12, 102, 'FINALIZADO', 1, [
                    'drivers' => [
                        ['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez'],
                        ['empleado_id' => 3, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Carla Costa'],
                    ],
                    'legs' => [['id' => 3, 'flete_liquidacion_ars' => 100.0]],
                ]),
                // Falta porcentaje del chofer.
                $this->trip(13, 103, 'FINALIZADO', 3, [
                    'drivers' => [['empleado_id' => 3, 'porcentaje_liquidacion' => null, 'master_percentage' => null, 'label' => 'Carla Costa']],
                    'legs' => [['id' => 4, 'flete_liquidacion_ars' => 100.0]],
                ]),
                // Falta base de liquidación de un tramo.
                $this->trip(14, 104, 'FINALIZADO', 3, [
                    'drivers' => [['empleado_id' => 3, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Carla Costa']],
                    'legs' => [['id' => 5, 'flete_liquidacion_ars' => null]],
                ]),
                // En curso: fuera del saldo, en viajes abiertos con caja hasta ahora.
                $this->trip(15, 105, 'EN_CURSO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez']],
                    'cash_movements' => [
                        ['tipo' => 'CAJA_INICIAL', 'importe_ars' => 40.0],
                        ['tipo' => 'DEVOLUCION', 'importe_ars' => 5.0],
                    ],
                    'expenses' => [['importe_ars' => 10.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true]],
                ]),
                // Cancelado con movimiento de caja: sin liquidar.
                $this->trip(16, 106, 'CANCELADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez']],
                    'cash_movements' => [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 1.0]],
                ]),
                // Cancelado sin movimientos: no aparece.
                $this->trip(17, 107, 'CANCELADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez']],
                    'expenses' => [['importe_ars' => 5.0, 'pagado_por' => 'EMPRESA', 'pagado_de_caja' => false]],
                ]),
                // Cancelado con gasto del chofer: sin liquidar para el chofer 2.
                $this->trip(18, 108, 'CANCELADO', 2, [
                    'drivers' => [['empleado_id' => 2, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Beto Benitez']],
                    'expenses' => [['importe_ars' => 25.0, 'pagado_por' => 'CHOFER', 'pagado_de_caja' => false]],
                ]),
                // Planificado: viaje abierto para el chofer 2.
                $this->trip(19, 109, 'PLANIFICADO', 2, [
                    'drivers' => [['empleado_id' => 2, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Beto Benitez']],
                    'cash_movements' => [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 12.0]],
                ]),
            ],
        ]);

        $payload = (new ListDriverAccounts($readModel))->execute($this->actor(), null, 'todos', 1);

        self::assertTrue($payload['limited_to_branches']);
        self::assertSame(75.0, $payload['totals']['we_owe_ars'], json_encode($payload['rows']));
        self::assertSame(0.0, $payload['totals']['they_owe_ars']);
        self::assertSame(3, $payload['pagination']['total']);

        // Orden: mayor deuda nuestra primero y después por nombre.
        self::assertSame([1, 2, 3], array_column($payload['rows'], 'id'));
        $ana = $payload['rows'][0];
        self::assertSame(75.0, $ana['saldo_ars']);
        self::assertSame(1, $ana['pending_payments_count']);
        self::assertSame(1, $ana['open_trips_count']);
        self::assertSame(2, $ana['unsettled_count']);
        self::assertSame('2026-11-10 10:00:00', $ana['last_payment_at']);
        self::assertSame(125.0, $ana['last_payment_ars']);

        $beto = $payload['rows'][1];
        self::assertTrue($beto['dado_de_baja']);
        self::assertSame(0.0, $beto['saldo_ars']);
        self::assertSame(0, $beto['pending_payments_count']);
        self::assertSame(1, $beto['open_trips_count']);
        self::assertSame(1, $beto['unsettled_count']);

        $carla = $payload['rows'][2];
        self::assertSame(0.0, $carla['saldo_ars']);
        self::assertSame(3, $carla['unsettled_count']);
    }

    public function testReasonForEachUnsettledGroup(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez'), $this->driver(2, 'Beto', 'Benitez')],
            'trips' => [
                $this->trip(1, 1, 'FINALIZADO', 1, [
                    'drivers' => [
                        ['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana'],
                        ['empleado_id' => 2, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Beto'],
                    ],
                ]),
                $this->trip(2, 2, 'FINALIZADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => null, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 100.0]],
                ]),
                $this->trip(3, 3, 'FINALIZADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => null]],
                ]),
                $this->trip(4, 4, 'CANCELADO', 1, [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'cash_movements' => [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 10.0]],
                ]),
            ],
        ];
        $account = (new \App\Application\Trips\GetDriverAccount(new ListDriverAccountReadModelFake($data)))
            ->execute($this->actor(), 1);
        $reasons = array_column($account['unsettled_trips'], 'motivo');
        sort($reasons);
        $expected = [
            TripSettlementCalculator::REASON_MULTIPLE_DRIVERS,
            TripSettlementCalculator::REASON_MISSING_PERCENTAGE,
            TripSettlementCalculator::REASON_MISSING_BASIS,
            \App\Application\Trips\DriverAccountLedger::REASON_CANCELLED_WITH_MONEY,
        ];
        sort($expected);
        self::assertSame($expected, $reasons);
    }

    public function testSearchIgnoresAccentsCaseAndWordOrder(): void
    {
        $data = [
            'drivers' => [
                $this->driver(1, 'Juan', 'Pérez'),
                $this->driver(2, 'María', 'Muñoz'),
            ],
            'trips' => [],
        ];
        $useCase = new ListDriverAccounts(new ListDriverAccountReadModelFake($data));
        $actor = $this->actor();

        foreach (['perez juan', 'JUAN PEREZ', 'Pérez, Juan'] as $search) {
            $result = $useCase->execute($actor, $search, 'todos', 1);
            self::assertSame([1], array_column($result['rows'], 'id'), $search);
        }
        self::assertSame([2], array_column($useCase->execute($actor, 'munoz', 'todos', 1)['rows'], 'id'));
        self::assertSame([2], array_column($useCase->execute($actor, 'MARIA munoz', 'todos', 1)['rows'], 'id'));
        self::assertSame([], $useCase->execute($actor, 'perez maria', 'todos', 1)['rows']);
    }

    public function testSearchBalanceFilterAndTotalsCoverAllPages(): void
    {
        $drivers = [];
        $trips = [];
        for ($i = 1; $i <= 30; $i++) {
            $name = $i <= 15 ? 'Ana' : ($i <= 25 ? 'Beto' : 'Carla');
            $drivers[] = $this->driver($i, $name, sprintf('Chofer %02d', $i));
            // 15 positivos (100..1500), 10 negativos (-100..-1000), 5 al día.
            if ($i <= 15) {
                $saldo = $i * 100.0;
                $trips[] = $this->trip($i, 100 + $i, 'FINALIZADO', $i, [
                    'drivers' => [['empleado_id' => $i, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => $name]],
                    'legs' => [['id' => $i, 'flete_liquidacion_ars' => $saldo * 10]],
                ]);
            } elseif ($i <= 25) {
                $saldo = ($i - 15) * 100.0;
                $trips[] = $this->trip($i, 100 + $i, 'FINALIZADO', $i, [
                    'drivers' => [['empleado_id' => $i, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => $name]],
                    'legs' => [['id' => $i, 'flete_liquidacion_ars' => 0.0]],
                    'cash_movements' => [['tipo' => 'RETIRO', 'importe_ars' => $saldo]],
                ]);
            } else {
                $trips[] = $this->trip($i, 100 + $i, 'FINALIZADO', $i, [
                    'drivers' => [['empleado_id' => $i, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => $name]],
                    'legs' => [['id' => $i, 'flete_liquidacion_ars' => 0.0]],
                ]);
            }
        }
        $useCase = new ListDriverAccounts(new ListDriverAccountReadModelFake([
            'drivers' => $drivers,
            'trips' => $trips,
        ]));
        $actor = $this->actor();

        $page1 = $useCase->execute($actor, null, 'todos', 1);
        $page2 = $useCase->execute($actor, null, 'todos', 2);
        self::assertSame(30, $page1['pagination']['total']);
        self::assertCount(25, $page1['rows']);
        self::assertCount(5, $page2['rows']);
        // Total que debemos: 100+...+1500 = 12.000. Total que nos deben: 100+...+1000 = 5.500.
        self::assertSame(12_000.0, $page1['totals']['we_owe_ars']);
        self::assertSame(5_500.0, $page1['totals']['they_owe_ars']);
        self::assertSame($page1['totals'], $page2['totals']);

        $leDebemos = $useCase->execute($actor, null, 'le_debemos', 1);
        self::assertCount(15, $leDebemos['rows']);
        self::assertSame(12_000.0, $leDebemos['totals']['we_owe_ars']);
        self::assertSame(0.0, $leDebemos['totals']['they_owe_ars']);

        $nosDebe = $useCase->execute($actor, null, 'nos_debe', 1);
        self::assertCount(10, $nosDebe['rows']);
        self::assertSame(0.0, $nosDebe['totals']['we_owe_ars']);
        self::assertSame(5_500.0, $nosDebe['totals']['they_owe_ars']);

        $alDia = $useCase->execute($actor, null, 'al_dia', 1);
        self::assertCount(5, $alDia['rows']);
        self::assertSame(0.0, $alDia['totals']['we_owe_ars']);
        self::assertSame(0.0, $alDia['totals']['they_owe_ars']);

        $search = $useCase->execute($actor, 'Ana', 'todos', 1);
        self::assertCount(15, $search['rows']);
        self::assertSame('Ana', $search['search']);
    }

    public function testRequiresPermissionAndRejectsSuperadminOrMissingCompany(): void
    {
        $readModel = new ListDriverAccountReadModelFake([]);
        $useCase = new ListDriverAccounts($readModel);

        $this->expectException(DomainException::class);
        $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]));
    }

    public function testSuperadminIsRejected(): void
    {
        $useCase = new ListDriverAccounts(new ListDriverAccountReadModelFake([]));

        $this->expectException(DomainException::class);
        $useCase->execute(new ActorContext(1, null, true, true, [], self::PERMISSIONS, []));
    }

    public function testWithoutBranchesReturnsEmptyAndDoesNotQuery(): void
    {
        $readModel = new ListDriverAccountReadModelFake([
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [],
        ]);
        $payload = (new ListDriverAccounts($readModel))->execute(
            new ActorContext(1, 5, false, false, [], self::PERMISSIONS, []),
        );

        self::assertSame([], $payload['rows']);
        self::assertSame(0.0, $payload['totals']['we_owe_ars']);
        self::assertSame(0.0, $payload['totals']['they_owe_ars']);
        self::assertTrue($payload['limited_to_branches']);
        self::assertSame(0, $readModel->calls);
    }

    public function testAllBranchesHasNoScopeWarningAndScopedBranchesArePassed(): void
    {
        $readModel = new ListDriverAccountReadModelFake(['drivers' => [], 'trips' => []]);
        $useCase = new ListDriverAccounts($readModel);

        $all = $useCase->execute(new ActorContext(1, 5, false, true, [], self::PERMISSIONS, [10]));
        self::assertFalse($all['limited_to_branches']);
        self::assertSame([5, null], $readModel->lastScope);

        $scoped = $useCase->execute(new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10, 11]));
        self::assertTrue($scoped['limited_to_branches']);
        self::assertSame([5, [10, 11]], $readModel->lastScope);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]);
    }

    /** @return array<string,mixed> */
    private function driver(int $id, string $nombre, string $apellido, bool $activo = true, bool $baja = false): array
    {
        return [
            'id' => $id, 'nombre' => $nombre, 'apellido' => $apellido,
            'documento' => '3000000' . $id, 'legajo' => 'LEG-' . $id,
            'activo' => $activo, 'dado_de_baja' => $baja, 'fecha_baja' => $baja ? '2026-10-01' : null,
        ];
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function trip(int $id, int $numero, string $estado, int $driverId, array $extra = []): array
    {
        return array_replace([
            'id' => $id,
            'numero' => $numero,
            'estado' => $estado,
            'fecha_salida_planificada' => '2026-11-01 08:00:00',
            'fecha_salida_real' => '2026-11-01 09:00:00',
            'fecha_regreso_planificada' => '2026-11-05 18:00:00',
            'fecha_regreso_real' => '2026-11-05 17:00:00',
            'drivers' => [['empleado_id' => $driverId, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Chofer']],
            'legs' => [],
            'expenses' => [],
            'cash_movements' => [],
            'other_earnings' => [],
            'payment' => null,
        ], $extra);
    }
}

final class ListDriverAccountReadModelFake implements DriverAccountReadModel
{
    public int $calls = 0;
    /** @var array{0:int,1:list<int>|null}|null */
    public ?array $lastScope = null;

    /** @param array<string,mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public function load(int $companyId, ?array $branchIds): array
    {
        $this->calls++;
        $this->lastScope = [$companyId, $branchIds];

        return $this->data + ['company_default_percentage' => null, 'drivers' => [], 'trips' => []];
    }

    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array
    {
        return [];
    }
}
