<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\AssignNeumaticOnTruck;
use App\Application\Neumaticos\MountNeumatic;
use App\Application\Neumaticos\MountNeumaticCommand;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticDepositStock;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Domain\Neumaticos\NeumaticStatus;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\InMemoryNeumaticAssembly;
use Tests\Support\Neumaticos\InMemoryNeumatics;

/**
 * Paridad entre asignar desde el armado del camión y colocar directamente con
 * `MountNeumatic`: ambas interfaces tienen que devolver el mismo resultado y
 * fallar con el mismo mensaje porque comparten las reglas de colocación.
 */
final class AssignNeumaticOnTruckParityTest extends TestCase
{
    public function testAssigningFromTheAssemblyAndMountingDirectlyGiveTheSameResultAndPersistTheSameData(): void
    {
        $direct = $this->fixture();
        $assembly = $this->fixture();
        $directTire = $this->seedTireInDeposit($direct, 'TSA 181917', 2);
        $assemblyTire = $this->seedTireInDeposit($assembly, 'TSA 181917', 2);
        $direct['tireId'] = $directTire;
        $assembly['tireId'] = $assemblyTire;

        $directResult = $direct['mount']->execute(
            $this->operator(),
            new MountNeumaticCommand($directTire, 10, 1, 'D', 'S', 130_500),
        );
        $assemblyResult = $assembly['assign']->execute(
            $this->operator(),
            10,
            10,
            $assemblyTire,
            1,
            'D',
            'S',
            130_500,
        );

        self::assertSame($directResult, $assemblyResult);
        self::assertSame([
            'equipment' => 'AB123CD · M10',
            'position' => 'Eje 1 · derecho · simple',
            'movedToBranch' => true,
            'depositExits' => 1,
        ], $assemblyResult);

        foreach ([$direct, $assembly] as $fixture) {
            $tireId = $fixture['tireId'];
            $tire = $fixture['store']->neumatics[$tireId];
            self::assertTrue($tire->isMounted());
            self::assertSame(1, $tire->branchId());
            self::assertSame(10, $tire->currentMounting()?->equipmentId);
            self::assertSame('Eje 1 · derecho · simple', $tire->currentMounting()?->position->label());
            self::assertSame(0, $fixture['store']->stock(4, $tireId));
            self::assertCount(1, $fixture['store']->movements);
            self::assertSame('SALIDA', $fixture['store']->movements[0]->type);
            self::assertSame(MountNeumatic::DEPOSIT_SHEET, $fixture['store']->movements[0]->sheetNumber);
            self::assertSame('Salida automática por colocación en AB123CD · M10', $fixture['store']->movements[0]->notes);
            self::assertSame(1, $fixture['store']->commits);
            self::assertSame(0, $fixture['store']->rollbacks);
        }

        self::assertSame($direct['recorder']->readings, $assembly['recorder']->readings);
        self::assertSame([[
            'equipment' => 10,
            'at' => '2026-11-25 12:00:00',
            'km' => 130_500,
            'reference' => 'Neumático TSA 181917 colocado: Eje 1 · derecho · simple',
        ]], $assembly['recorder']->readings);
    }

    public function testOccupiedSpotRejectionIsTheSameThroughBothInterfaces(): void
    {
        $direct = $this->fixture();
        $assembly = $this->fixture();
        $this->seedMountedTire($direct, 'TSA 100');
        $this->seedMountedTire($assembly, 'TSA 100');
        $directTire = $this->seedTire($direct, 'TSA 200', 1);
        $assemblyTire = $this->seedTire($assembly, 'TSA 200', 1);

        $directMessage = $this->exceptionMessage(static fn () => $direct['mount']->execute(
            $direct['operator'],
            new MountNeumaticCommand($directTire, 10, 1, 'I', 'S', 2_000),
        ));
        $assemblyMessage = $this->exceptionMessage(static fn () => $assembly['assign']->execute(
            $assembly['operator'],
            10,
            10,
            $assemblyTire,
            1,
            'I',
            'S',
            2_000,
        ));

        self::assertSame(
            'La posición Eje 1 · izquierdo · simple de AB123CD · M10 ya la ocupa el neumático TSA 100.',
            $directMessage,
        );
        self::assertSame($directMessage, $assemblyMessage);
        self::assertFalse($direct['store']->neumatics[$directTire]->isMounted());
        self::assertFalse($assembly['store']->neumatics[$assemblyTire]->isMounted());
        self::assertSame(0, $direct['store']->commits);
        self::assertSame(0, $assembly['store']->commits);
        self::assertSame(1, $direct['store']->rollbacks);
        self::assertSame(1, $assembly['store']->rollbacks);
    }

    public function testUnmountableStateRejectionIsTheSameThroughBothInterfaces(): void
    {
        $direct = $this->fixture();
        $assembly = $this->fixture();
        $directTire = $this->seedTire($direct, 'TSA 300', 1);
        $assemblyTire = $this->seedTire($assembly, 'TSA 300', 1);
        foreach ([$direct, $assembly] as $fixture) {
            $tireId = $fixture === $direct ? $directTire : $assemblyTire;
            $fixture['store']->neumatics[$tireId]->changeStatus(
                NeumaticStatus::IN_REPAIR,
                new DateTimeImmutable('2026-11-02'),
                'Pinchadura',
            );
        }

        $directMessage = $this->exceptionMessage(static fn () => $direct['mount']->execute(
            $direct['operator'],
            new MountNeumaticCommand($directTire, 10, 1, 'I', 'S', 2_000),
        ));
        $assemblyMessage = $this->exceptionMessage(static fn () => $assembly['assign']->execute(
            $assembly['operator'],
            10,
            10,
            $assemblyTire,
            1,
            'I',
            'S',
            2_000,
        ));

        self::assertSame('Un neumático en estado "En reparación" no se puede colocar en un equipo.', $directMessage);
        self::assertSame($directMessage, $assemblyMessage);
        self::assertSame(0, $direct['store']->commits);
        self::assertSame(0, $assembly['store']->commits);
        self::assertSame(1, $direct['store']->rollbacks);
        self::assertSame(1, $assembly['store']->rollbacks);
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        $assembly = new InMemoryNeumaticAssembly();
        $assembly->companyId = 7;
        $assembly->branches = [
            ['id' => 1, 'companyId' => 7, 'name' => 'Oberá'],
            ['id' => 2, 'companyId' => 7, 'name' => 'Posadas'],
        ];
        $assembly->equipment = [
            10 => [
                'id' => 10, 'branchId' => 1, 'label' => 'AB123CD · M10',
                'plate' => 'AB123CD', 'code' => 'M10', 'kmActual' => 125_000,
                'controlsKm' => true, 'tractor' => true, 'trailer' => false,
            ],
            11 => [
                'id' => 11, 'branchId' => 1, 'label' => 'SEM11 · S11',
                'plate' => 'SEM11', 'code' => 'S11', 'kmActual' => null,
                'controlsKm' => true, 'tractor' => false, 'trailer' => true,
            ],
        ];
        $assembly->trailers = [10 => [$assembly->equipment[11]]];

        $store = new InMemoryNeumatics();
        $store->branches = [1 => 7, 2 => 7];
        $store->deposits = [4 => ['company' => 7, 'branch' => 2]];
        $recorder = new class implements NeumaticReadingRecorder {
            /** @var list<array<string, mixed>> */
            public array $readings = [];

            public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
            {
                $this->readings[] = [
                    'equipment' => $equipmentId,
                    'at' => $at->format('Y-m-d H:i:s'),
                    'km' => $kilometers,
                    'reference' => $reference,
                ];
            }
        };
        $mount = new MountNeumatic($store, $store, $assembly, $recorder, $store, $store);
        $assign = new AssignNeumaticOnTruck($assembly, $assembly, $mount);

        return [
            'assembly' => $assembly,
            'store' => $store,
            'recorder' => $recorder,
            'mount' => $mount,
            'assign' => $assign,
            'operator' => $this->operator(),
            'tireId' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function seedTire(array $fixture, string $number, int $branchId): int
    {
        return (int) $fixture['store']->add(
            Neumatic::register(7, $branchId, new NeumaticNumber($number), new DateTimeImmutable('2026-11-01')),
            12,
        );
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function seedTireInDeposit(array $fixture, string $number, int $branchId): int
    {
        $tireId = $this->seedTire($fixture, $number, $branchId);
        $fixture['store']->stocks['4:' . $tireId] = NeumaticDepositStock::reconstitute(4, $tireId, 1);

        return $tireId;
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function seedMountedTire(array $fixture, string $number): int
    {
        $tire = Neumatic::register(7, 1, new NeumaticNumber($number), new DateTimeImmutable('2026-11-01'));
        $tire->mount(10, new NeumaticPosition(1, 'I', 'S'), new DateTimeImmutable('2026-11-02'), 1_000);

        return (int) $fixture['store']->add($tire, 12);
    }

    private function exceptionMessage(callable $operation): string
    {
        try {
            $operation();
            self::fail('La operación debía rechazarse.');
        } catch (DomainException $exception) {
            return $exception->getMessage();
        }
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }
}
