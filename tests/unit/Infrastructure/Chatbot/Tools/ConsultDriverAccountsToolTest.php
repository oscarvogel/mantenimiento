<?php

declare(strict_types=1);

use App\Application\Chatbot\Support\ReadToolPolicy;
use App\Application\Identity\ActorContext;
use App\Application\Trips\GetDriverAccount;
use App\Application\Trips\ListDriverAccounts;
use App\Application\Trips\Port\DriverAccountReadModel;
use App\Infrastructure\Chatbot\Tools\ConsultDriverAccountsTool;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use PHPUnit\Framework\TestCase;

final class ConsultDriverAccountsToolTest extends TestCase
{
    public function testCapabilityContractAndPermissionPolicy(): void
    {
        $registry = new StaticToolRegistry();
        $tool = $registry->find('consultar_cuenta_choferes');
        self::assertNotNull($tool);
        self::assertFalse($tool->isWrite);
        self::assertSame('viajes.liquidacion_chofer.ver', $tool->permission);
        self::assertSame(ConsultDriverAccountsTool::class, $tool->handlerClass);
        self::assertSame('VIA-01', $tool->capability?->id);
        self::assertTrue(ReadToolPolicy::validArguments($tool, []));
        self::assertTrue(ReadToolPolicy::validArguments($tool, ['busqueda' => 'Ana']));
        self::assertFalse(ReadToolPolicy::validArguments($tool, ['otro' => 'x']));
        self::assertFalse(ReadToolPolicy::validArguments($tool, ['busqueda' => '   ']));

        $authorized = $this->actor(['chatbot.usar', 'viajes.liquidacion_chofer.ver']);
        self::assertTrue(ReadToolPolicy::available($tool, $authorized));
        self::assertFalse(ReadToolPolicy::available($tool, $this->actor(['chatbot.usar', 'viajes.ver'])));
    }

    public function testHandlerRejectsActorWithoutPermissionUsingTheSameUseCases(): void
    {
        $tool = $this->tool($this->oneDriverData());

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');
        $tool->execute([], $this->actor(['chatbot.usar', 'viajes.ver']));
    }

    public function testSingleResultReturnsBalancePendingAndLink(): void
    {
        $tool = $this->tool($this->oneDriverData());
        $result = $tool->execute(['busqueda' => 'Ana'], $this->actor());

        self::assertSame('single', $result['match']);
        self::assertSame(1, $result['driver']['id']);
        self::assertSame('Ana Alvarez', $result['driver']['nombre']);
        self::assertSame(100.0, $result['saldo_ars']);
        self::assertSame(1, $result['pending_payments_count']);
        self::assertCount(1, $result['pending_payments']);
        self::assertSame(1, $result['pending_payments'][0]['viaje_id']);
        self::assertStringEndsWith('/viajes/cuentas-choferes/1', $result['links']['detail']);
        self::assertStringEndsWith('/viajes/cuentas-choferes', $result['links']['list']);
        self::assertTrue($result['limited_to_branches']);
    }

    public function testPendingPaymentLinksOnlyAppearWithTripsViewPermission(): void
    {
        $tool = $this->tool($this->oneDriverData());
        $withoutTripsView = $tool->execute(
            [],
            $this->actor(['chatbot.usar', 'viajes.liquidacion_chofer.ver']),
        );
        self::assertSame('single', $withoutTripsView['match']);
        self::assertSame(1, $withoutTripsView['pending_payments_count']);
        self::assertSame([], $withoutTripsView['pending_payments'][0]['links']);

        $withTripsView = $tool->execute([], $this->actor());
        self::assertStringEndsWith('/viajes/operativos/1', $withTripsView['pending_payments'][0]['links']['detail']);
        self::assertStringEndsWith('/viajes/operativos/1/liquidacion-chofer', $withTripsView['pending_payments'][0]['links']['settlement']);
    }

    public function testSeveralMatchesReturnCandidatesWithBalanceWithoutChoosingOne(): void
    {
        $data = [
            'drivers' => [
                ['id' => 1, 'nombre' => 'Ana', 'apellido' => 'Alvarez', 'documento' => null, 'legajo' => null, 'activo' => true, 'dado_de_baja' => false, 'fecha_baja' => null],
                ['id' => 2, 'nombre' => 'Ana', 'apellido' => 'Benitez', 'documento' => null, 'legajo' => null, 'activo' => true, 'dado_de_baja' => false, 'fecha_baja' => null],
            ],
            'trips' => [
                $this->finalizedTrip(1, 1, 1, 1000.0),
                $this->finalizedTrip(2, 2, 2, 500.0),
            ],
        ];
        $result = $this->tool($data)->execute(['busqueda' => 'Ana'], $this->actor());

        self::assertSame('multiple', $result['match']);
        self::assertArrayNotHasKey('driver', $result);
        self::assertArrayNotHasKey('saldo_ars', $result);
        self::assertSame(2, $result['total']);
        self::assertCount(2, $result['candidates']);
        $balances = array_column($result['candidates'], 'saldo_ars');
        sort($balances);
        self::assertSame([50.0, 100.0], $balances);
        foreach ($result['candidates'] as $candidate) {
            self::assertArrayHasKey('driver_id', $candidate);
            self::assertArrayHasKey('links', $candidate);
            self::assertStringEndsWith('/viajes/cuentas-choferes/' . $candidate['driver_id'], $candidate['links']['detail']);
        }
    }

    public function testNoMatchesReturnsNoneWithoutCandidates(): void
    {
        $result = $this->tool($this->oneDriverData())->execute(['busqueda' => 'Inexistente'], $this->actor());

        self::assertSame('none', $result['match']);
        self::assertSame([], $result['candidates']);
        self::assertStringEndsWith('/viajes/cuentas-choferes', $result['links']['list']);
    }

    private function tool(array $data): ConsultDriverAccountsTool
    {
        $readModel = new ConsultDriverAccountReadModelFake($data);

        return new ConsultDriverAccountsTool(
            new ListDriverAccounts($readModel),
            new GetDriverAccount($readModel),
        );
    }

    private function actor(array $permissions = ['chatbot.usar', 'viajes.liquidacion_chofer.ver', 'viajes.ver']): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], $permissions, [10]);
    }

    /** @return array<string,mixed> */
    private function oneDriverData(): array
    {
        return [
            'drivers' => [[
                'id' => 1, 'nombre' => 'Ana', 'apellido' => 'Alvarez', 'documento' => null, 'legajo' => null,
                'activo' => true, 'dado_de_baja' => false, 'fecha_baja' => null,
            ]],
            'trips' => [$this->finalizedTrip(1, 1, 1, 1000.0)],
        ];
    }

    /** @return array<string,mixed> */
    private function finalizedTrip(int $id, int $number, int $driverId, float $liquidationArs): array
    {
        return [
            'id' => $id, 'numero' => $number, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-11-01 08:00:00',
            'fecha_salida_real' => '2026-11-01 09:00:00',
            'fecha_regreso_planificada' => '2026-11-05 18:00:00',
            'fecha_regreso_real' => '2026-11-05 17:00:00',
            'drivers' => [['empleado_id' => $driverId, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Chofer']],
            'legs' => [['id' => $id, 'flete_liquidacion_ars' => $liquidationArs]],
            'expenses' => [], 'cash_movements' => [], 'other_earnings' => [], 'payment' => null,
        ];
    }
}

final class ConsultDriverAccountReadModelFake implements DriverAccountReadModel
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
