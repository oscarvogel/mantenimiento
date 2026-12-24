<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\DriverAccountLedger;
use App\Application\Trips\GetDriverAccount;
use App\Application\Trips\Port\DriverAccountReadModel;
use App\Domain\Trips\TripSettlementCalculator;
use PHPUnit\Framework\TestCase;

final class GetDriverAccountTest extends TestCase
{
    private const PERMISSIONS = ['viajes.ver', 'viajes.liquidacion_chofer.ver'];

    public function testBuildsSortedMovementsWithRunningBalanceAndFreezesPaidTrips(): void
    {
        $data = [
            'company_default_percentage' => 10.0,
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [
                $this->trip(50, 150, 'FINALIZADO', [
                    'fecha_regreso_real' => '2026-11-05 18:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 1000.0]],
                    'other_earnings' => [['empleado_id' => 1, 'importe_ars' => 50.0]],
                ]),
                // Pagado: se usan los importes congelados, no los datos actuales del viaje.
                $this->trip(40, 140, 'FINALIZADO', [
                    'fecha_regreso_real' => null,
                    'fecha_salida_real' => null,
                    'fecha_salida_planificada' => '2026-11-01 08:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 50.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => 999_999.0]],
                    'payment' => [
                        'id' => 7, 'empleado_id' => 1, 'fecha_pago' => '2026-11-02 09:00:00',
                        'comision_ars' => 10.0, 'otros_haberes_ars' => 0.0, 'gastos_chofer_ars' => 0.0,
                        'anticipos_ars' => 0.0, 'caja_ars' => 0.0, 'total_ars' => 10.0,
                        'medio_pago' => 'Efectivo', 'comprobante' => 'REC-9',
                    ],
                ]),
            ],
        ];
        $account = (new GetDriverAccount(new GetDriverAccountReadModelFake($data)))
            ->execute($this->actor(), 1);

        self::assertSame(150.0, $account['current_balance_ars']);
        self::assertSame(150.0, $account['final_balance_ars']);
        self::assertSame(0.0, $account['previous_balance_ars']);
        // Primero el viaje 40 (01/11) y después el 50 (05/11).
        self::assertSame([40, 40, 50, 50], array_column($account['movements'], 'viaje_id'));
        self::assertSame([1, 6, 1, 2], array_column($account['movements'], 'numero_renglon'));
        $paidCommission = $account['movements'][0];
        self::assertSame(10.0, $paidCommission['importe_ars']);
        self::assertSame('A_FAVOR', $paidCommission['direccion']);
        $paidPayment = $account['movements'][1];
        self::assertSame('Pago', $paidPayment['concepto']);
        self::assertSame('EN_CONTRA', $paidPayment['direccion']);
        self::assertSame('2026-11-02 09:00:00', $paidPayment['fecha_pago']);
        self::assertSame('Efectivo', $paidPayment['medio_pago']);
        self::assertSame('REC-9', $paidPayment['comprobante']);
        self::assertSame(0.0, $paidPayment['saldo_ars']);
        self::assertSame(100.0, $account['movements'][2]['saldo_ars']);
        self::assertSame(150.0, $account['movements'][3]['saldo_ars']);
    }

    public function testNegativePaymentShowsCompanyCreditCancelledAsFavorAndNetsZero(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [
                $this->trip(60, 160, 'FINALIZADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'payment' => [
                        'id' => 8, 'empleado_id' => 1, 'fecha_pago' => '2026-11-06 10:00:00',
                        'comision_ars' => 0.0, 'otros_haberes_ars' => 0.0, 'gastos_chofer_ars' => 0.0,
                        'anticipos_ars' => 100.0, 'caja_ars' => 0.0, 'total_ars' => -100.0,
                        'medio_pago' => null, 'comprobante' => null,
                    ],
                ]),
            ],
        ];
        $account = (new GetDriverAccount(new GetDriverAccountReadModelFake($data)))->execute($this->actor(), 1);

        self::assertSame(0.0, $account['current_balance_ars']);
        self::assertCount(2, $account['movements']);
        self::assertSame('Adelantos de sueldo', $account['movements'][0]['concepto']);
        self::assertSame('EN_CONTRA', $account['movements'][0]['direccion']);
        self::assertSame(100.0, $account['movements'][0]['importe_ars']);
        self::assertSame('Saldo a favor de la empresa cancelado', $account['movements'][1]['concepto']);
        self::assertSame('A_FAVOR', $account['movements'][1]['direccion']);
        self::assertSame(100.0, $account['movements'][1]['importe_ars']);
        self::assertSame(0.0, $account['movements'][1]['saldo_ars']);
        self::assertSame([], $account['pending_payments']);
    }

    public function testPaidTripShowsPaymentOnPaymentDateAndPeriodFilterKeepsDebtBeforeIt(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [
                $this->trip(70, 170, 'FINALIZADO', [
                    'fecha_regreso_real' => '2026-11-10 17:00:00',
                    'payment' => [
                        'id' => 9, 'empleado_id' => 1, 'fecha_pago' => '2026-12-05 09:30:00',
                        'comision_ars' => 100.0, 'otros_haberes_ars' => 0.0, 'gastos_chofer_ars' => 0.0,
                        'anticipos_ars' => 0.0, 'caja_ars' => 0.0, 'total_ars' => 100.0,
                        'medio_pago' => 'Transferencia', 'comprobante' => 'R-9',
                    ],
                ]),
            ],
        ];
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake($data));

        $account = $useCase->execute($this->actor(), 1);
        self::assertCount(2, $account['movements']);
        $commission = $account['movements'][0];
        $payment = $account['movements'][1];
        self::assertSame('Comisión', $commission['concepto']);
        self::assertSame('2026-11-10', $commission['fecha']);
        self::assertSame(100.0, $commission['saldo_ars']);
        self::assertSame('Pago', $payment['concepto']);
        self::assertSame('2026-12-05', $payment['fecha']);
        self::assertSame(0.0, $payment['saldo_ars']);

        $period = $useCase->execute($this->actor(), 1, '2026-12-01', '2026-12-31');
        self::assertSame(0.0, $period['current_balance_ars']);
        self::assertSame(100.0, $period['previous_balance_ars']);
        self::assertSame(0.0, $period['final_balance_ars']);
        self::assertCount(1, $period['movements']);
        self::assertSame('Pago', $period['movements'][0]['concepto']);

        $beforePayment = $useCase->execute($this->actor(), 1, null, '2026-12-04');
        self::assertSame(100.0, $beforePayment['final_balance_ars']);
        self::assertCount(1, $beforePayment['movements']);
        self::assertSame('Comisión', $beforePayment['movements'][0]['concepto']);
    }

    public function testUnsettledAndOpenTripsStayOutOfBalanceWithTheirReasons(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez'), $this->driver(2, 'Beto', 'Benitez')],
            'trips' => [
                $this->trip(1, 101, 'FINALIZADO', [
                    'drivers' => [
                        ['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana'],
                        ['empleado_id' => 2, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Beto'],
                    ],
                ]),
                $this->trip(2, 102, 'FINALIZADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => null, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 100.0]],
                ]),
                $this->trip(3, 103, 'FINALIZADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => null]],
                ]),
                $this->trip(4, 104, 'CANCELADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'cash_movements' => [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 10.0]],
                ]),
                $this->trip(5, 105, 'CANCELADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'expenses' => [['importe_ars' => 5.0, 'pagado_por' => 'EMPRESA', 'pagado_de_caja' => false]],
                ]),
                $this->trip(6, 106, 'EN_CURSO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'cash_movements' => [
                        ['tipo' => 'CAJA_INICIAL', 'importe_ars' => 100.0],
                        ['tipo' => 'RETIRO', 'importe_ars' => 20.0],
                        ['tipo' => 'DEVOLUCION', 'importe_ars' => 5.0],
                    ],
                    'expenses' => [['importe_ars' => 30.0, 'pagado_por' => 'CAJA', 'pagado_de_caja' => true]],
                ]),
            ],
        ];
        $account = (new GetDriverAccount(new GetDriverAccountReadModelFake($data)))->execute($this->actor(), 1);

        self::assertSame(0.0, $account['current_balance_ars']);
        self::assertSame([], $account['movements']);
        self::assertSame([
            TripSettlementCalculator::REASON_MULTIPLE_DRIVERS,
            TripSettlementCalculator::REASON_MISSING_PERCENTAGE,
            TripSettlementCalculator::REASON_MISSING_BASIS,
            DriverAccountLedger::REASON_CANCELLED_WITH_MONEY,
        ], array_column($account['unsettled_trips'], 'motivo'));
        self::assertCount(1, $account['open_trips']);
        self::assertSame(120.0, $account['open_trips'][0]['entregado_ars']);
        self::assertSame(5.0, $account['open_trips'][0]['devuelto_ars']);
        self::assertSame(30.0, $account['open_trips'][0]['gastado_ars']);
    }

    public function testPreviousBalanceAndPeriodFinalDoNotChangeCurrentBalance(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [
                $this->trip(10, 110, 'FINALIZADO', [
                    'fecha_regreso_real' => '2026-10-10 10:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 1000.0]],
                ]),
                $this->trip(20, 120, 'FINALIZADO', [
                    'fecha_regreso_real' => '2026-11-10 10:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => 500.0]],
                ]),
                $this->trip(30, 130, 'FINALIZADO', [
                    'fecha_regreso_real' => '2026-12-10 10:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 3, 'flete_liquidacion_ars' => 700.0]],
                ]),
            ],
        ];
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake($data));

        $filtered = $useCase->execute($this->actor(), 1, '2026-11-01', '2026-11-30');
        self::assertSame(220.0, $filtered['current_balance_ars']);
        self::assertSame(100.0, $filtered['previous_balance_ars']);
        self::assertSame(150.0, $filtered['final_balance_ars']);
        self::assertCount(1, $filtered['movements']);
        self::assertSame(20, $filtered['movements'][0]['viaje_id']);
        self::assertSame('2026-11-01', $filtered['filters']['from']);
        self::assertSame('2026-11-30', $filtered['filters']['to']);

        $onlyFrom = $useCase->execute($this->actor(), 1, '2026-11-01', null);
        self::assertSame(100.0, $onlyFrom['previous_balance_ars']);
        self::assertSame(220.0, $onlyFrom['final_balance_ars']);
        self::assertCount(2, $onlyFrom['movements']);

        $unfiltered = $useCase->execute($this->actor(), 1);
        self::assertSame(0.0, $unfiltered['previous_balance_ars']);
        self::assertSame(220.0, $unfiltered['final_balance_ars']);
        self::assertSame(220.0, $unfiltered['current_balance_ars']);
    }

    public function testInvalidOrInvertedDatesAreRejected(): void
    {
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake([]));

        foreach ([
            ['2026-02-30', null, 'no es válida'],
            ['2026-13-01', null, 'no es válida'],
            ['abc', null, 'no es válida'],
            [null, '2026-12-32', 'no es válida'],
        ] as [$from, $to, $message]) {
            try {
                $useCase->execute($this->actor(), 1, $from, $to);
                self::fail('La fecha inválida debía ser rechazada.');
            } catch (DomainException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }

        try {
            $useCase->execute($this->actor(), 1, '2026-11-30', '2026-11-01');
            self::fail('La fecha invertida debía ser rechazada.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('posterior', $exception->getMessage());
        }
    }

    public function testForeignDriverOutsideScopeAndEmptyBranchesAreRejected(): void
    {
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake([
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [],
        ]));

        foreach ([
            [$this->actor(), 99],
            [new ActorContext(1, 5, false, false, [], self::PERMISSIONS, []), 1],
        ] as [$actor, $driverId]) {
            try {
                $useCase->execute($actor, $driverId);
                self::fail('El chofer debía estar fuera de alcance.');
            } catch (DomainException $exception) {
                self::assertSame('El chofer solicitado no existe o no está autorizado.', $exception->getMessage());
            }
        }
    }

    public function testRequiresPermissionAndRejectsSuperadmin(): void
    {
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake([]));

        try {
            $useCase->execute(new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]), 1);
            self::fail('Sin permiso debía rechazar.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('permiso', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $useCase->execute(new ActorContext(1, null, true, true, [], self::PERMISSIONS, []), 1);
    }

    public function testLinksAreOnlyIncludedWithTripsViewPermission(): void
    {
        $data = [
            'drivers' => [$this->driver(1, 'Ana', 'Alvarez')],
            'trips' => [
                $this->trip(1, 101, 'FINALIZADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 1000.0]],
                ]),
                $this->trip(2, 102, 'EN_CURSO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                ]),
                $this->trip(3, 103, 'CANCELADO', [
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana']],
                    'cash_movements' => [['tipo' => 'CAJA_INICIAL', 'importe_ars' => 10.0]],
                ]),
            ],
        ];
        $useCase = new GetDriverAccount(new GetDriverAccountReadModelFake($data));

        $withTripView = $useCase->execute($this->actor(), 1);
        self::assertArrayHasKey('settlement_url', $withTripView['pending_payments'][0]);
        self::assertArrayHasKey('trip_url', $withTripView['movements'][0]);
        self::assertArrayHasKey('trip_url', $withTripView['open_trips'][0]);
        self::assertArrayHasKey('trip_url', $withTripView['unsettled_trips'][0]);

        $withoutTripView = $useCase->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.liquidacion_chofer.ver'], [10]),
            1,
        );
        self::assertArrayNotHasKey('settlement_url', $withoutTripView['pending_payments'][0]);
        self::assertArrayNotHasKey('trip_url', $withoutTripView['pending_payments'][0]);
        self::assertArrayNotHasKey('trip_url', $withoutTripView['movements'][0]);
        self::assertArrayNotHasKey('trip_url', $withoutTripView['open_trips'][0]);
        self::assertArrayNotHasKey('trip_url', $withoutTripView['unsettled_trips'][0]);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], self::PERMISSIONS, [10]);
    }

    /** @return array<string,mixed> */
    private function driver(int $id, string $nombre, string $apellido): array
    {
        return [
            'id' => $id, 'nombre' => $nombre, 'apellido' => $apellido,
            'documento' => null, 'legajo' => null, 'activo' => true,
            'dado_de_baja' => false, 'fecha_baja' => null,
        ];
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function trip(int $id, int $numero, string $estado, array $extra = []): array
    {
        return array_replace([
            'id' => $id,
            'numero' => $numero,
            'estado' => $estado,
            'fecha_salida_planificada' => '2026-11-01 08:00:00',
            'fecha_salida_real' => '2026-11-01 09:00:00',
            'fecha_regreso_planificada' => '2026-11-05 18:00:00',
            'fecha_regreso_real' => '2026-11-05 17:00:00',
            'drivers' => [],
            'legs' => [],
            'expenses' => [],
            'cash_movements' => [],
            'other_earnings' => [],
            'payment' => null,
        ], $extra);
    }
}

final class GetDriverAccountReadModelFake implements DriverAccountReadModel
{
    /** @param array<string,mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public function load(int $companyId, ?array $branchIds): array
    {
        return $this->data + ['company_default_percentage' => null, 'drivers' => [], 'trips' => []];
    }

    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array
    {
        return [];
    }
}
