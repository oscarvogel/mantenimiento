<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\AssignNeumaticOnTruck;
use App\Application\Neumaticos\MountNeumatic;
use App\Application\Neumaticos\NeumaticAccess;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Application\Neumaticos\RegisterDepositMovement;
use App\Application\Neumaticos\RegisterDepositMovementCommand;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Domain\Neumaticos\NeumaticStatus;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\InMemoryNeumaticAssembly;
use Tests\Support\Neumaticos\InMemoryNeumatics;

final class AssignNeumaticOnTruckTest extends TestCase
{
    private InMemoryNeumaticAssembly $assembly;
    private InMemoryNeumatics $store;
    private AssignNeumaticOnTruck $assign;
    /** @var list<array{equipment: int, at: string, km: int, reference: string, user: int}> */
    private array $readings = [];
    private ?string $readingError = null;

    protected function setUp(): void
    {
        $this->assembly = new InMemoryNeumaticAssembly();
        $this->assembly->companyId = 7;
        $this->assembly->branches = [
            ['id' => 1, 'companyId' => 7, 'name' => 'Oberá'],
            ['id' => 2, 'companyId' => 7, 'name' => 'Posadas'],
        ];
        $this->assembly->equipment = [
            10 => $this->equipment(10, 1, 'AB123CD · M10', true, false, true),
            11 => $this->equipment(11, 2, 'SEM11 · S11', false, true, true),
            12 => $this->equipment(12, 1, 'SEM12 · S12', false, true, true),
            20 => $this->equipment(20, 1, 'ZZ999ZZ · M20', true, false, true),
            30 => $this->equipment(30, 1, 'MAQ1 · MAQ1', false, false, false),
        ];
        $this->assembly->trailers = [
            10 => [
                $this->equipment(11, 2, 'SEM11 · S11', false, true, true),
                $this->equipment(12, 1, 'SEM12 · S12', false, true, true),
            ],
            20 => [],
        ];

        $this->store = new InMemoryNeumatics();
        $this->store->branches = [1 => 7, 2 => 7];
        $this->store->deposits = [4 => ['company' => 7, 'branch' => 1]];

        $recorder = new class ($this) implements NeumaticReadingRecorder {
            public function __construct(private readonly AssignNeumaticOnTruckTest $test)
            {
            }

            public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
            {
                $this->test->recordReading($actor, $equipmentId, $at, $kilometers, $reference);
            }
        };
        $mount = new MountNeumatic(
            $this->store,
            $this->store,
            $this->assembly,
            $recorder,
            $this->store,
            $this->store,
        );
        $this->assign = new AssignNeumaticOnTruck($this->assembly, $this->assembly, $mount);
    }

    public function recordReading(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        if ($this->readingError !== null) {
            throw new DomainException($this->readingError);
        }
        $this->readings[] = [
            'equipment' => $equipmentId,
            'at' => $at->format('Y-m-d H:i:s'),
            'km' => $kilometers,
            'reference' => $reference,
            'user' => $actor->userId(),
        ];
    }

    public function testAssignsOnTheTractorAndRecordsTheReadingWithTheUnitKilometers(): void
    {
        $tireId = $this->addTire('TSA 1', 1);

        $result = $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'D', 'S', 126_000);

        self::assertSame([
            'equipment' => 'AB123CD · M10',
            'position' => 'Eje 1 · derecho · simple',
            'movedToBranch' => false,
            'depositExits' => 0,
        ], $result);
        self::assertTrue($this->store->neumatics[$tireId]->isMounted());
        self::assertSame(10, $this->store->neumatics[$tireId]->currentMounting()?->equipmentId);
        self::assertSame('Eje 1 · derecho · simple', $this->store->neumatics[$tireId]->currentMounting()?->position->label());
        self::assertSame([[
            'equipment' => 10,
            'at' => '2026-11-25 12:00:00',
            'km' => 126_000,
            'reference' => 'Neumático TSA 1 colocado: Eje 1 · derecho · simple',
            'user' => 12,
        ]], $this->readings);
        self::assertSame(1, $this->store->commits, 'la única transacción la abre MountNeumatic');
        self::assertSame(0, $this->store->rollbacks);
    }

    public function testAssignsOnASemiWithItsOwnSavedConfigurationAndMovesTheBranch(): void
    {
        $this->assembly->layouts[11] = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']);
        $tireId = $this->addTire('TSA 2', 1);
        $actor = new ActorContext(12, 7, false, false, [], ['neumaticos.operar'], [1, 2]);

        $result = $this->assign->execute($actor, 10, 11, $tireId, 1, 'I', 'S', 5_000);

        self::assertSame('SEM11 · S11', $result['equipment']);
        self::assertSame('Eje 1 · izquierdo · simple', $result['position']);
        self::assertTrue($result['movedToBranch']);
        self::assertSame(2, $this->store->neumatics[$tireId]->branchId());
        self::assertSame(11, $this->store->neumatics[$tireId]->currentMounting()?->equipmentId);
        self::assertSame(11, $this->readings[0]['equipment']);
        self::assertSame(5_000, $this->readings[0]['km']);
    }

    public function testAssignsOnASemiWithoutKmControlAndRecordsTheReadingOnTheTractor(): void
    {
        $this->assembly->equipment[11]['controlsKm'] = false;
        $this->assembly->trailers[10][0]['controlsKm'] = false;
        $tireId = $this->addTire('TSA 2B', 1);

        $result = $this->assign->execute($this->operator(), 10, 11, $tireId, 1, 'I', 'E', 126_000);

        self::assertSame('SEM11 · S11', $result['equipment']);
        self::assertSame('Eje 1 · izquierdo · exterior', $result['position']);
        self::assertTrue($this->store->neumatics[$tireId]->isMounted());
        self::assertSame(11, $this->store->neumatics[$tireId]->currentMounting()?->equipmentId);
        self::assertSame([[
            'equipment' => 10,
            'at' => '2026-11-25 12:00:00',
            'km' => 126_000,
            'reference' => 'Neumático TSA 2B colocado: Eje 1 · izquierdo · exterior',
            'user' => 12,
        ]], $this->readings);
        self::assertSame(1, $this->store->commits);
        self::assertSame(0, $this->store->rollbacks);
    }

    public function testRejectsUnitsWithoutKmControlWhenNoTruckCanRegisterTheReading(): void
    {
        $this->assembly->equipment[10]['controlsKm'] = false;
        $this->assembly->equipment[11]['controlsKm'] = false;
        $this->assembly->trailers[10][0]['controlsKm'] = false;
        $semiTireId = $this->addTire('TSA 2C', 1);
        $tractorTireId = $this->addTire('TSA 2D', 1);

        foreach ([[11, 1, 'I', 'E', $semiTireId], [10, 1, 'I', 'S', $tractorTireId]] as [$equipmentId, $axle, $side, $slot, $tireId]) {
            try {
                $this->assign->execute($this->operator(), 10, $equipmentId, $tireId, $axle, $side, $slot, 126_000);
                self::fail(sprintf('Aceptó asignar en el equipo %d sin control de km en ninguna unidad.', $equipmentId));
            } catch (DomainException $exception) {
                self::assertSame(
                    'La unidad no controla kilometraje y no hay un camión que pueda registrar la lectura.',
                    $exception->getMessage(),
                );
            }
        }

        self::assertSame(0, $this->store->commits);
        self::assertSame(0, $this->store->rollbacks);
        self::assertSame([], $this->readings);
        self::assertFalse($this->store->neumatics[$semiTireId]->isMounted());
        self::assertFalse($this->store->neumatics[$tractorTireId]->isMounted());
    }

    public function testSavedConfigurationOverridesTheSuggestedLayout(): void
    {
        $tireId = $this->addTire('TSA 3', 1);

        try {
            $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'I', 'E', 1_000);
            self::fail('Aceptó una posición exterior en el eje 1 sugerido como simple.');
        } catch (DomainException $exception) {
            self::assertSame('La posición no pertenece a la configuración de ejes del equipo.', $exception->getMessage());
        }
        self::assertSame(0, $this->store->commits);
        self::assertSame([], $this->readings);

        $this->assembly->layouts[10] = NeumaticAxleLayout::fromAxles([1 => 'DOBLE']);
        $result = $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'I', 'E', 1_000);

        self::assertSame('Eje 1 · izquierdo · exterior', $result['position']);
        self::assertTrue($this->store->neumatics[$tireId]->isMounted());
    }

    public function testRejectsAPositionOutsideTheEquipmentConfiguration(): void
    {
        $tireId = $this->addTire('TSA 4', 1);

        foreach ([[1, 'I', 'E'], [4, 'D', 'S']] as [$axle, $side, $slot]) {
            try {
                $this->assign->execute($this->operator(), 10, 10, $tireId, $axle, $side, $slot, 1_000);
                self::fail(sprintf('Aceptó la posición %d %s %s.', $axle, $side, $slot));
            } catch (DomainException $exception) {
                self::assertSame('La posición no pertenece a la configuración de ejes del equipo.', $exception->getMessage());
            }
        }

        self::assertSame(0, $this->store->commits);
        self::assertSame([], $this->readings);
        self::assertFalse($this->store->neumatics[$tireId]->isMounted());
    }

    public function testRejectsInvalidTruckOrEquipmentComposition(): void
    {
        $tireId = $this->addTire('TSA 5', 1);
        $cases = [
            [99, 10, 'El camión no existe, no está activo o no está autorizado.'],
            [11, 11, 'El camión no existe, no está activo o no está autorizado.'],
            [10, 20, 'El equipo elegido no pertenece al camión seleccionado.'],
            [10, 99, 'El equipo elegido no pertenece al camión seleccionado.'],
            [10, 30, 'El equipo elegido no pertenece al camión seleccionado.'],
        ];

        foreach ($cases as [$tractorId, $equipmentId, $message]) {
            try {
                $this->assign->execute($this->operator(), $tractorId, $equipmentId, $tireId, 1, 'I', 'S', 1_000);
                self::fail(sprintf('Aceptó camión %d y equipo %d.', $tractorId, $equipmentId));
            } catch (DomainException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame(0, $this->store->commits);
        self::assertSame([], $this->readings);
        self::assertFalse($this->store->neumatics[$tireId]->isMounted());
    }

    public function testRejectsNegativeKilometersBeforeTouchingTheTire(): void
    {
        $tireId = $this->addTire('TSA 6', 1);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Los km de la unidad no pueden ser negativos.');

        try {
            $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'I', 'S', -1);
        } finally {
            self::assertSame(0, $this->store->commits);
            self::assertSame(0, $this->store->rollbacks);
            self::assertFalse($this->store->neumatics[$tireId]->isMounted());
        }
    }

    public function testRejectsViewersAndTheGlobalSuperAdmin(): void
    {
        $tireId = $this->addTire('TSA 7', 1);
        $actors = [
            new ActorContext(13, 7, false, true, [], ['neumaticos.ver'], []),
            new ActorContext(1, null, true, true, [], ['neumaticos.operar'], []),
        ];

        foreach ($actors as $actor) {
            try {
                $this->assign->execute($actor, 10, 10, $tireId, 1, 'I', 'S', 1_000);
                self::fail('Aceptó un actor sin permiso de operación de empresa.');
            } catch (DomainException $exception) {
                self::assertSame('No tenés permiso para asignar neumáticos en el armado.', $exception->getMessage());
            }
        }

        self::assertSame(0, $this->store->commits);
        self::assertFalse($this->store->neumatics[$tireId]->isMounted());
    }

    public function testDelegatesUnmountableStateAndOccupiedPositionRulesToMountNeumatic(): void
    {
        $unmountable = $this->store->add(
            Neumatic::register(7, 1, new NeumaticNumber('TSA 8'), new DateTimeImmutable('2026-11-01')),
            12,
        );
        $this->store->neumatics[$unmountable]->changeStatus(NeumaticStatus::IN_REPAIR, new DateTimeImmutable('2026-11-02'), 'Pinchadura');

        try {
            $this->assign->execute($this->operator(), 10, 10, $unmountable, 1, 'I', 'S', 1_000);
            self::fail('Aceptó un neumático en reparación.');
        } catch (DomainException $exception) {
            self::assertSame('Un neumático en estado "En reparación" no se puede colocar en un equipo.', $exception->getMessage());
        }
        self::assertSame(1, $this->store->rollbacks);
        self::assertSame(0, $this->store->commits);

        $first = $this->addTire('TSA 9', 1);
        $second = $this->addTire('TSA 10', 1);
        $this->assign->execute($this->operator(), 10, 10, $first, 1, 'I', 'S', 1_000);

        try {
            $this->assign->execute($this->operator(), 10, 10, $second, 1, 'I', 'S', 1_000);
            self::fail('Aceptó una posición ocupada.');
        } catch (DomainException $exception) {
            self::assertSame('La posición Eje 1 · izquierdo · simple de AB123CD · M10 ya la ocupa el neumático TSA 9.', $exception->getMessage());
        }
        self::assertFalse($this->store->neumatics[$second]->isMounted());
        self::assertSame(2, $this->store->rollbacks);
        self::assertSame(1, $this->store->commits);
    }

    public function testATireOutsideTheActorBranchScopeLooksNotFound(): void
    {
        $tireId = $this->addTire('TSA 11', 2);
        $actor = new ActorContext(12, 7, false, false, [], ['neumaticos.operar'], [1]);

        try {
            $this->assign->execute($actor, 10, 10, $tireId, 1, 'I', 'S', 1_000);
            self::fail('Aceptó un neumático fuera de las sucursales del actor.');
        } catch (DomainException $exception) {
            self::assertSame(NeumaticAccess::NOT_FOUND, $exception->getMessage());
        }

        self::assertSame(0, $this->store->commits);
        self::assertFalse($this->store->neumatics[$tireId]->isMounted());
    }

    public function testAssigningFromADepositGeneratesTheAutomaticExitThroughMountNeumatic(): void
    {
        $tireId = $this->addTire('TSA 12', 1);
        (new RegisterDepositMovement($this->store, $this->store, $this->store, $this->store))
            ->execute($this->operator(), new RegisterDepositMovementCommand('ENTRADA', 4, $tireId, 1, 'PL-1'));

        $result = $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'I', 'S', 2_000);

        self::assertSame('AB123CD · M10', $result['equipment']);
        self::assertTrue($this->store->neumatics[$tireId]->isMounted());
        self::assertSame(1, $result['depositExits']);
        self::assertSame(0, $this->store->stock(4, $tireId));
        $exit = $this->store->movements[1];
        self::assertSame('SALIDA', $exit->type);
        self::assertSame(MountNeumatic::DEPOSIT_SHEET, $exit->sheetNumber);
        self::assertSame('Salida automática por colocación en AB123CD · M10', $exit->notes);
    }

    public function testAFailedMeasurementReadingRollsBackTheMountingAndPropagatesTheExistingError(): void
    {
        $tireId = $this->addTire('TSA 13', 1);
        $this->readingError = 'El tipo de equipo no controla kilometraje.';

        try {
            $this->assign->execute($this->operator(), 10, 10, $tireId, 1, 'I', 'S', 1_000);
            self::fail('La asignación siguió aunque Medición rechazó la lectura.');
        } catch (DomainException $exception) {
            self::assertSame('El tipo de equipo no controla kilometraje.', $exception->getMessage());
        }

        self::assertFalse($this->store->neumatics[$tireId]->isMounted());
        self::assertSame([], $this->readings);
        self::assertSame(0, $this->store->commits);
        self::assertSame(1, $this->store->rollbacks);
    }

    private function addTire(string $number, int $branchId): int
    {
        return $this->store->add(
            Neumatic::register(7, $branchId, new NeumaticNumber($number), new DateTimeImmutable('2026-11-01')),
            12,
        );
    }

    /** @return array<string, mixed> */
    private function equipment(int $id, int $branchId, string $label, bool $tractor, bool $trailer, bool $controlsKm): array
    {
        [$plate, $code] = explode(' · ', $label);

        return [
            'id' => $id,
            'branchId' => $branchId,
            'label' => $label,
            'plate' => $plate,
            'code' => $code,
            'kmActual' => null,
            'controlsKm' => $controlsKm,
            'tractor' => $tractor,
            'trailer' => $trailer,
        ];
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }
}
