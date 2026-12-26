<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Chatbot\Confirmation;

use App\Application\Assets\Port\EquipmentRepository;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\Port\ReadingPreventiveUnitOfWork;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\Measurement\Port\Clock as MeasurementClock;
use App\Application\Measurement\Port\ReadingRepository;
use App\Application\Measurement\Port\UnitOfWork;
use App\Application\Measurement\RegisterReadingHandler;
use App\Application\PreventiveMaintenance\EquipmentForPlan;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\Port\Clock as PreventiveClock;
use App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository;
use App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository;
use App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Domain\Assets\Equipment;
use App\Domain\Assets\EquipmentType;
use App\Domain\Measurement\EquipmentReading;
use App\Domain\PreventiveMaintenance\AvisoPlan;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Domain\PreventiveMaintenance\UsoActual;
use App\Infrastructure\Chatbot\Tools\AgentWriteCapabilities;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegisterReadingCapabilityTest extends TestCase
{
    private const NOW = '2026-12-26 10:30:45';

    public function testPreviewShowsKilometersAndHoursWithoutPersisting(): void
    {
        $now = $this->now();
        [$capability, $equipmentRepo, $readings] = $this->makeCapability(
            [$this->equipment()],
            $now,
        );

        $preview = $capability->preview($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => '2026-12-26 10:30:00',
            'kilometers' => 189_234,
            'hours' => '121.0',
        ]);

        self::assertSame('Registrar lectura', $preview['title']);
        self::assertStringContainsString('189.234 km', $preview['summary']);
        self::assertStringContainsString('121,0 h', $preview['summary']);
        self::assertStringContainsString('CAM-01 (AB589ZB)', $preview['summary']);
        self::assertStringContainsString('26/12/2026 10:30', $preview['summary']);
        $items = $this->items($preview);
        self::assertSame('CAM-01 (AB589ZB)', $items['Equipo']);
        self::assertSame('100.000 km', $items['Lectura actual (km)']);
        self::assertSame('189.234 km', $items['Lectura nueva (km)']);
        self::assertSame('+89.234 km', $items['Diferencia (km)']);
        self::assertSame('120,5 h', $items['Lectura actual (horas)']);
        self::assertSame('121,0 h', $items['Lectura nueva (horas)']);
        self::assertSame('+0,5 h', $items['Diferencia (horas)']);
        self::assertSame('26/12/2026 10:30', $items['Fecha']);
        self::assertArrayNotHasKey('Advertencia', $items);
        self::assertSame(0, $equipmentRepo->updates);
        self::assertSame([], $readings->items);
    }

    public function testPreviewOnlyShowsDimensionsApplicableToEquipmentAndReading(): void
    {
        $equipment = $this->equipment(
            kilometers: null,
            hours: null,
            tracksKilometers: false,
            tracksHours: true,
        );
        [$capability] = $this->makeCapability([$equipment], $this->now());

        $preview = $capability->preview($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'hours' => '50.0',
        ]);

        $items = $this->items($preview);
        self::assertArrayHasKey('Lectura actual (horas)', $items);
        self::assertSame('Sin lectura previa', $items['Lectura actual (horas)']);
        self::assertSame('50,0 h', $items['Lectura nueva (horas)']);
        self::assertSame('Primera lectura registrada', $items['Diferencia (horas)']);
        self::assertArrayNotHasKey('Lectura actual (km)', $items);
        self::assertArrayNotHasKey('Lectura nueva (km)', $items);
    }

    public function testPreviewWarnsAboutImplausibleKilometricJump(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());

        $preview = $capability->preview($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 11_515_914,
        ]);

        $items = $this->items($preview);
        self::assertSame('+11.415.914 km', $items['Diferencia (km)']);
        self::assertArrayHasKey('Advertencia', $items);
        self::assertStringContainsString('error de carga', $items['Advertencia']);
        self::assertStringContainsString('no se actualiza', $items['Advertencia']);
    }

    public function testRejectsInvalidArgumentsStrictly(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());
        $valid = [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 101_000,
        ];

        $invalid = [
            'extra field' => $valid + ['branch_id' => 7],
            'missing values' => ['equipment_id' => 10, 'recorded_at' => self::NOW],
            'negative km' => ['kilometers' => -1] + $valid,
            'string km' => ['kilometers' => '101000'] + $valid,
            'two decimals hours' => ['hours' => '12.34'] + $valid,
            'non string hours' => ['hours' => 12.5] + $valid,
            'model date instead canonical' => ['date' => '2026-12-26'] + array_diff_key($valid, ['recorded_at' => true]),
        ];

        foreach ($invalid as $label => $arguments) {
            try {
                $capability->preview($this->actor(), 7, $arguments);
                self::fail('Se aceptó un argumento inválido: ' . $label);
            } catch (ConfirmationError $exception) {
                self::assertSame(422, $exception->getCode(), $label);
            }
        }
    }

    public function testRejectsDomainRulesAndRegressionsEvenWithCorrectionPermission(): void
    {
        $cases = [
            'inactive equipment' => [
                $this->equipment(status: Equipment::INACTIVE),
                ['kilometers' => 101_000],
                ['chatbot.usar', 'lecturas.cargar', 'lecturas.corregir'],
                'baja',
            ],
            'type without kilometers' => [
                $this->equipment(tracksKilometers: false, tracksHours: true),
                ['kilometers' => 101_000],
                ['chatbot.usar', 'lecturas.cargar'],
                'no controla kilometraje',
            ],
            'type without hours' => [
                $this->equipment(tracksKilometers: true, tracksHours: false),
                ['hours' => '121.0'],
                ['chatbot.usar', 'lecturas.cargar'],
                'no controla horómetro',
            ],
            'kilometer regression with correction permission' => [
                $this->equipment(),
                ['kilometers' => 99_999],
                ['chatbot.usar', 'lecturas.cargar', 'lecturas.corregir'],
                'corrección formal',
            ],
            'hours regression with correction permission' => [
                $this->equipment(),
                ['hours' => '120.4'],
                ['chatbot.usar', 'lecturas.cargar', 'lecturas.corregir'],
                'corrección formal',
            ],
        ];

        foreach ($cases as $label => [$equipment, $values, $permissions, $expectedMessage]) {
            [$capability] = $this->makeCapability([$equipment], $this->now());
            $actor = new ActorContext(4, 5, false, false, ['Operador'], $permissions, [7]);
            try {
                $capability->preview($actor, 7, [
                    'equipment_id' => 10,
                    'recorded_at' => self::NOW,
                ] + $values);
                self::fail('Se aceptó una lectura inválida: ' . $label);
            } catch (ConfirmationError $exception) {
                self::assertSame(422, $exception->getCode(), $label);
                self::assertStringContainsStringIgnoringCase($expectedMessage, $exception->getMessage(), $label);
            }
        }
    }

    public function testEqualCurrentValuesAreAllowed(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());

        $preview = $capability->preview($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 100_000,
            'hours' => '120.5',
        ]);

        $items = $this->items($preview);
        self::assertSame('0 km', $items['Diferencia (km)']);
        self::assertSame('0,0 h', $items['Diferencia (horas)']);
    }

    public function testDeniesMissingPermissionUnauthorizedBranchForeignCompanyAndMovedEquipment(): void
    {
        $now = $this->now();

        [$capability] = $this->makeCapability([$this->equipment()], $now);
        $this->expectError(
            fn () => $capability->preview(
                new ActorContext(4, 5, false, false, [], ['chatbot.usar'], [7]),
                7,
                ['equipment_id' => 10, 'recorded_at' => self::NOW, 'kilometers' => 101_000],
            ),
            403,
        );
        $this->expectError(
            fn () => $capability->preview($this->actor(branches: [8]), 7, [
                'equipment_id' => 10, 'recorded_at' => self::NOW, 'kilometers' => 101_000,
            ]),
            403,
        );
        $this->expectError(
            fn () => $capability->preview($this->actor(), 7, [
                'equipment_id' => 99, 'recorded_at' => self::NOW, 'kilometers' => 101_000,
            ]),
            404,
            'No se encontró la propuesta o su conversación.',
        );

        $foreign = $this->equipment(companyId: 6);
        [$foreignCapability] = $this->makeCapability([$foreign], $now);
        $this->expectError(
            fn () => $foreignCapability->preview($this->actor(), 7, [
                'equipment_id' => 10, 'recorded_at' => self::NOW, 'kilometers' => 101_000,
            ]),
            404,
        );

        $otherBranch = $this->equipment(branchId: 8);
        [$otherBranchCapability] = $this->makeCapability([$otherBranch], $now);
        $this->expectError(
            fn () => $otherBranchCapability->preview($this->actor(), 7, [
                'equipment_id' => 10, 'recorded_at' => self::NOW, 'kilometers' => 101_000,
            ]),
            404,
        );

        $moved = $this->equipment(branchId: 8);
        [$movedCapability] = $this->makeCapability([$moved], $now);
        $this->expectError(
            fn () => $movedCapability->preview($this->actor(branches: [7, 8]), 7, [
                'equipment_id' => 10, 'recorded_at' => self::NOW, 'kilometers' => 101_000,
            ]),
            409,
        );
    }

    public function testResolveArgumentsUsesApplicationTimezoneAndDateRules(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());

        self::assertSame([
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 189_234,
            'hours' => '121.0',
        ], $capability->resolveArguments([
            'equipment_id' => 10,
            'kilometers' => 189_234,
            'hours' => '121,0',
        ]));

        self::assertSame(self::NOW, $capability->resolveArguments([
            'equipment_id' => 10, 'kilometers' => 101_000, 'date' => '2026-12-26',
        ])['recorded_at']);
        self::assertSame('2026-12-25 12:00:00', $capability->resolveArguments([
            'equipment_id' => 10, 'kilometers' => 101_000, 'date' => '2026-12-25',
        ])['recorded_at']);

        foreach (['2026-12-27', '2026-02-30', '26/12/2026', 'ayer'] as $date) {
            try {
                $capability->resolveArguments([
                    'equipment_id' => 10, 'kilometers' => 101_000, 'date' => $date,
                ]);
                self::fail('Se aceptó una fecha inválida: ' . $date);
            } catch (ConfirmationError $exception) {
                self::assertSame(422, $exception->getCode(), $date);
            }
        }

        try {
            $capability->resolveArguments(['equipment_id' => 10, 'kilometers' => 101_000, 'branch_id' => 7]);
            self::fail('Se aceptó un campo extra del modelo.');
        } catch (ConfirmationError $exception) {
            self::assertSame(422, $exception->getCode());
        }
        try {
            $capability->resolveArguments(['equipment_id' => 10]);
            self::fail('Se aceptó una lectura sin km ni horas.');
        } catch (ConfirmationError $exception) {
            self::assertSame(422, $exception->getCode());
        }
    }

    public function testExecuteBuildsManualCommandAndReportsSavedValuesAndOverduePlans(): void
    {
        $now = $this->now();
        $plan = PlanMantenimiento::reconstituir(
            12, 5, 10, 3,
            10_000, null, null,
            1_000, null, null,
            90_000, null, null,
            100_000, null, null,
            'MEDIA', true, null,
        );
        [$capability, $equipmentRepo, $readings] = $this->makeCapability(
            [$this->equipment()],
            $now,
            [$plan],
            new UsoActual(105_000, 1215),
        );
        $key = str_repeat('a', 64);

        $result = $capability->execute($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => '2026-12-26 10:00:00',
            'kilometers' => 105_000,
            'hours' => '121.5',
        ], $key);

        self::assertCount(1, $readings->items);
        $reading = $readings->items[0];
        self::assertSame(EquipmentReading::MANUAL, $reading->origin());
        self::assertSame('AGENTE:' . $key, $reading->originReference());
        self::assertSame('2026-12-26 10:00:00', $reading->recordedAt()->format('Y-m-d H:i:s'));
        self::assertSame(105_000, $reading->measurement()->kilometers());
        self::assertSame('121.5', $reading->measurement()->hours());
        self::assertSame(1, $equipmentRepo->updates);
        self::assertSame('Lectura registrada: 105.000 km y 121,5 h. El odómetro del equipo quedó en 105.000 km. El horómetro del equipo quedó en 121,5 h. Quedó 1 plan vencido.', $result['summary']);
        self::assertSame(1, $result['reading_id']);
        self::assertSame(10, $result['equipment_id']);
        self::assertSame(105_000, $result['current_kilometers']);
        self::assertSame('121.5', $result['current_hours']);
        self::assertSame(1, $result['overdue_plans']);
    }

    public function testExecuteTruncatesOriginReferenceTo100Characters(): void
    {
        [$capability, , $readings] = $this->makeCapability([$this->equipment()], $this->now());
        $key = str_repeat('b', 100);

        $capability->execute($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 101_000,
        ], $key);

        $reference = $readings->items[0]->originReference();
        self::assertSame(100, strlen((string) $reference));
        self::assertSame('AGENTE:' . substr($key, 0, 93), $reference);
    }

    public function testExecuteDoesNotClaimOdometerUpdateOnImplausibleJump(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());

        $result = $capability->execute($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 11_515_914,
        ], str_repeat('c', 64));

        self::assertStringContainsString('Lectura registrada: 11.515.914 km.', $result['summary']);
        self::assertStringContainsString('no se actualizó', $result['summary']);
        self::assertStringNotContainsString('quedó en', $result['summary']);
        self::assertSame(100_000, $result['current_kilometers']);
    }

    public function testExecuteOmitsNoOverduePhraseWhenNoPlansWereEvaluated(): void
    {
        [$capability] = $this->makeCapability([$this->equipment()], $this->now());

        $result = $capability->execute($this->actor(), 7, [
            'equipment_id' => 10,
            'recorded_at' => self::NOW,
            'kilometers' => 101_000,
        ], str_repeat('d', 64));

        self::assertSame(
            'Lectura registrada: 101.000 km. El odómetro del equipo quedó en 101.000 km.',
            $result['summary'],
        );
        self::assertStringNotContainsString('planes vencidos', $result['summary']);
    }

    public function testWriteDefinitionIsSeparateAndReadCatalogStaysIntact(): void
    {
        $definitions = iterator_to_array(AgentWriteCapabilities::definitions(), false);
        self::assertCount(1, $definitions);
        $tool = $definitions[0];
        self::assertSame(RegisterReadingCapability::NAME, $tool->name);
        self::assertTrue($tool->isWrite);
        self::assertTrue($tool->confirmationRequired);
        self::assertSame('lecturas.cargar', $tool->permission);
        self::assertSame(['equipment_id', 'kilometers', 'hours', 'date'], array_keys($tool->parameters));
        self::assertTrue($tool->parameters['equipment_id']['required'] ?? true);
        self::assertFalse($tool->parameters['kilometers']['required'] ?? true);
        self::assertFalse($tool->parameters['hours']['required'] ?? true);
        self::assertFalse($tool->parameters['date']['required'] ?? true);

        self::assertCount(1, AgentWriteCapabilities::availableFor($this->actor()));
        self::assertCount(0, AgentWriteCapabilities::availableFor($this->actor(permissions: ['chatbot.usar'])));
        self::assertCount(0, AgentWriteCapabilities::availableFor(
            new ActorContext(1, null, true, true, [], ['chatbot.usar', 'lecturas.cargar'], []),
        ));

        $registry = new StaticToolRegistry();
        self::assertCount(13, $registry->all());
        self::assertNull($registry->find(RegisterReadingCapability::NAME));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW, new DateTimeZone('America/Argentina/Buenos_Aires'));
    }

    private function actor(
        array $permissions = ['chatbot.usar', 'lecturas.cargar'],
        array $branches = [7],
    ): ActorContext {
        return new ActorContext(4, 5, false, false, ['Operador'], $permissions, $branches);
    }

    private function equipment(
        int $companyId = 5,
        int $branchId = 7,
        ?int $kilometers = 100_000,
        ?string $hours = '120.5',
        string $status = Equipment::ACTIVE,
        bool $tracksKilometers = true,
        bool $tracksHours = true,
    ): Equipment {
        return Equipment::reconstitute(
            10,
            $companyId,
            $branchId,
            new EquipmentType(3, 'Camión', $tracksKilometers, $tracksHours),
            'CAM-01',
            'AB589ZB',
            $status,
            new DateTimeImmutable('2026-01-01'),
            $status === Equipment::INACTIVE ? new DateTimeImmutable('2026-02-01') : null,
            null,
            $kilometers,
            $hours,
        );
    }

    /**
     * @param list<Equipment> $equipment
     * @param list<PlanMantenimiento> $plans
     * @return array{0:RegisterReadingCapability,1:RegisterReadingEquipmentFake,2:RegisterReadingReadingsFake}
     */
    private function makeCapability(
        array $equipment,
        DateTimeImmutable $now,
        array $plans = [],
        ?UsoActual $usage = null,
    ): array {
        $equipmentRepo = new RegisterReadingEquipmentFake($equipment);
        $readings = new RegisterReadingReadingsFake();
        $notices = new RegisterReadingNoticesFake();
        $clock = new RegisterReadingClockFake($now);
        $preventiveClock = new RegisterReadingPreventiveClockFake($now);
        $register = new RegisterReadingHandler(
            $equipmentRepo,
            $readings,
            new RegisterReadingUnitOfWorkFake(),
        );
        $reevaluate = new ReevaluateEquipmentAfterReading(
            new RegisterReadingPlansFake($plans),
            new RegisterReadingAssetsFake($usage),
            $preventiveClock,
            new EvaluadorVencimiento(),
            new MaterializarAvisoVencido($notices),
            $notices,
        );
        $coordinator = new RegisterReadingAndReevaluate(
            $register,
            $reevaluate,
            new RegisterReadingOuterUnitOfWorkFake(),
            $clock,
        );

        return [
            new RegisterReadingCapability($equipmentRepo, $coordinator, $clock),
            $equipmentRepo,
            $readings,
        ];
    }

    /** @param array<string, mixed> $preview @return array<string, string> */
    private function items(array $preview): array
    {
        $items = [];
        foreach ($preview['items'] as $item) {
            $items[$item['label']] = $item['value'];
        }

        return $items;
    }

    private function expectError(callable $operation, int $code, ?string $message = null): void
    {
        try {
            $operation();
            self::fail('Se esperaba un error de confirmación.');
        } catch (ConfirmationError $exception) {
            self::assertSame($code, $exception->getCode());
            if ($message !== null) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }
}

final class RegisterReadingEquipmentFake implements EquipmentRepository
{
    public int $updates = 0;

    /** @param array<int, Equipment> $equipment */
    public function __construct(private array $equipment)
    {
        $indexed = [];
        foreach ($equipment as $item) {
            $indexed[(int) $item->id()] = $item;
        }
        $this->equipment = $indexed;
    }

    public function codeExists(int $companyId, string $code): bool
    {
        return false;
    }

    public function add(Equipment $equipment, int $actorUserId): int
    {
        return 1;
    }

    public function findForUpdate(int $equipmentId, int $companyId): ?Equipment
    {
        $equipment = $this->equipment[$equipmentId] ?? null;
        if ($equipment === null || $equipment->companyId() !== $companyId) {
            return null;
        }

        return clone $equipment;
    }

    public function updateCurrentUsage(Equipment $equipment, int $actorUserId): void
    {
        ++$this->updates;
        $this->equipment[(int) $equipment->id()] = clone $equipment;
    }
}

final class RegisterReadingReadingsFake implements ReadingRepository
{
    /** @var list<EquipmentReading> */
    public array $items = [];

    public function append(EquipmentReading $reading): int
    {
        $this->items[] = $reading;

        return count($this->items);
    }
}

final class RegisterReadingUnitOfWorkFake implements UnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}

final class RegisterReadingOuterUnitOfWorkFake implements ReadingPreventiveUnitOfWork
{
    public function transactional(callable $operation): mixed
    {
        return $operation();
    }
}

final class RegisterReadingClockFake implements MeasurementClock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class RegisterReadingPreventiveClockFake implements PreventiveClock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class RegisterReadingPlansFake implements PlanMantenimientoRepository
{
    /** @param list<PlanMantenimiento> $plans */
    public function __construct(private array $plans)
    {
    }

    public function findScoped(int $companyId, int $planId, ?array $branchIds, bool $forUpdate = false): ?PlanMantenimiento
    {
        return null;
    }

    public function existsActive(int $companyId, int $equipmentId, int $serviceTypeId, ?array $branchIds): bool
    {
        return false;
    }

    public function listActiveScoped(int $companyId, ?array $branchIds): array
    {
        return $this->plans;
    }

    public function save(PlanMantenimiento $plan, int $actorUserId): int
    {
        return 1;
    }
}

final class RegisterReadingAssetsFake implements PreventiveAssetGateway
{
    public function __construct(private readonly ?UsoActual $usage)
    {
    }

    public function findScoped(int $companyId, int $equipmentId, ?array $branchIds): ?EquipmentForPlan
    {
        return new EquipmentForPlan(
            $equipmentId,
            $companyId,
            7,
            true,
            true,
            true,
            $this->usage ?? new UsoActual(null, null),
        );
    }
}

final class RegisterReadingNoticesFake implements MaintenanceNoticeRepository
{
    public function findByCycleKey(int $companyId, int $planId, string $cycleKey): ?AvisoPlan
    {
        return null;
    }

    public function findScoped(int $companyId, int $noticeId, ?array $branchIds, bool $forUpdate = false): ?AvisoPlan
    {
        return null;
    }

    public function pendingForCycle(int $companyId, int $planId, string $claveCiclo): array
    {
        return [];
    }

    public function save(AvisoPlan $notice, ?int $actorUserId): int
    {
        if ($notice->empresaId() <= 0) {
            throw new RuntimeException('Aviso inválido.');
        }

        return 1;
    }
}
