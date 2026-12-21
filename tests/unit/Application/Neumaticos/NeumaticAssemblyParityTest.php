<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\AssignNeumaticOnTruck;
use App\Application\Neumaticos\MountNeumatic;
use App\Application\Neumaticos\MountNeumaticCommand;
use App\Application\Neumaticos\RegisterDepositMovement;
use App\Application\Neumaticos\RegisterDepositMovementCommand;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticStatus;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\InMemoryNeumaticAssembly;
use Tests\Support\Neumaticos\InMemoryNeumatics;
use Tests\Support\Neumaticos\RecordingNeumaticReadings;

/**
 * Paridad entre la asignación desde el armado y `MountNeumatic`: el armado
 * delega en el mismo caso de uso y no duplica reglas de ocupación, estado,
 * sucursal, depósito ni lectura.
 */
final class NeumaticAssemblyParityTest extends TestCase
{
    public function testOccupiedSpotRejectsAssignWithTheSameRuleAndMessageAsMountNeumatic(): void
    {
        [$store, $assembly, , $mount, $assign, $ids] = $this->scenario(['TSA 1', 'TSA 2']);

        $mount->execute($this->operator(), new MountNeumaticCommand($ids[0], 10, 2, 'I', 'E', 1000));

        $directMessage = $this->capturedMessage(fn () => $mount->execute(
            $this->operator(),
            new MountNeumaticCommand($ids[1], 10, 2, 'I', 'E', 1000),
        ));
        $assignMessage = $this->capturedMessage(fn () => $assign->execute(
            $this->operator(),
            10,
            10,
            $ids[1],
            2,
            'I',
            'E',
            1000,
        ));

        self::assertSame($directMessage, $assignMessage);
        self::assertSame(
            'La posición Eje 2 · izquierdo · exterior de AB123CD · M10 ya la ocupa el neumático TSA 1.',
            $assignMessage,
        );
    }

    public function testNonMountableTireRejectsAssignWithTheSameMessageAsMountNeumatic(): void
    {
        [$store, , , $mount, $assign, $ids] = $this->scenario(['TSA 1']);
        $store->neumatics[$ids[0]]->changeStatus(
            NeumaticStatus::IN_REPAIR,
            new DateTimeImmutable('2026-11-02 08:00:00'),
            'Pinchadura',
        );

        $directMessage = $this->capturedMessage(fn () => $mount->execute(
            $this->operator(),
            new MountNeumaticCommand($ids[0], 10, 1, 'I', 'S', 1000),
        ));
        $assignMessage = $this->capturedMessage(fn () => $assign->execute(
            $this->operator(),
            10,
            10,
            $ids[0],
            1,
            'I',
            'S',
            1000,
        ));

        self::assertSame($directMessage, $assignMessage);
        self::assertSame(
            'Un neumático en estado "En reparación" no se puede colocar en un equipo.',
            $assignMessage,
        );
    }

    public function testAssigningOnASemiHasTheSameEffectsAsMountNeumatic(): void
    {
        [$directStore, , $directReadings, $directMount, , $directIds] = $this->scenario(['TSA 1']);
        [$assignStore, , $assignReadings, , $assign, $assignIds] = $this->scenario(['TSA 1']);
        $this->depositTire($directStore, $directIds[0]);
        $this->depositTire($assignStore, $assignIds[0]);

        $direct = $directMount->execute(
            $this->operator(),
            new MountNeumaticCommand($directIds[0], 11, 1, 'D', 'E', 20000),
        );
        $assigned = $assign->execute($this->operator(), 10, 11, $assignIds[0], 1, 'D', 'E', 20000);

        self::assertSame($direct, $assigned);
        self::assertTrue($assigned['movedToBranch']);
        self::assertSame(1, $assigned['depositExits']);
        self::assertSame($directReadings->readings, $assignReadings->readings);

        $directTire = $directStore->neumatics[$directIds[0]];
        $assignedTire = $assignStore->neumatics[$assignIds[0]];
        self::assertSame($directTire->branchId(), $assignedTire->branchId());
        self::assertSame(2, $assignedTire->branchId());
        self::assertSame($directTire->currentMounting()?->equipmentId, $assignedTire->currentMounting()?->equipmentId);
        self::assertSame(11, $assignedTire->currentMounting()?->equipmentId);
        self::assertSame('Eje 1 · derecho · exterior', $assignedTire->currentMounting()?->position->spotLabel());
        self::assertSame(0, $directStore->stock(4, $directIds[0]));
        self::assertSame(0, $assignStore->stock(4, $assignIds[0]));
        self::assertSame($directStore->movements[1]->type, $assignStore->movements[1]->type);
        self::assertSame($directStore->movements[1]->sheetNumber, $assignStore->movements[1]->sheetNumber);
    }

    public function testSemiWithoutKmControlAssignHasSameEffectsAsMountNeumaticWithReadingOnTractor(): void
    {
        [$directStore, $directAssembly, $directReadings, $directMount, , $directIds] = $this->scenario(['TSA 1']);
        [$assignStore, $assignAssembly, $assignReadings, , $assign, $assignIds] = $this->scenario(['TSA 1']);
        foreach ([$directAssembly, $assignAssembly] as $assembly) {
            $assembly->equipment[11]['controlsKm'] = false;
            $assembly->trailers[10][0]['controlsKm'] = false;
            // El tractor (10) conserva controlsKm = true.
        }

        $direct = $directMount->execute(
            $this->operator(),
            new MountNeumaticCommand($directIds[0], 11, 1, 'D', 'E', 20000, readingEquipmentId: 10),
        );
        $assigned = $assign->execute($this->operator(), 10, 11, $assignIds[0], 1, 'D', 'E', 20000);

        self::assertSame($direct, $assigned);
        self::assertSame('CC789DD · SEM-1', $assigned['equipment']);
        self::assertSame($directReadings->readings, $assignReadings->readings);
        self::assertSame([[
            'equipment' => 10,
            'at' => '2026-11-25 12:00:00',
            'km' => 20000,
            'reference' => 'Neumático TSA 1 colocado: Eje 1 · derecho · exterior',
        ]], $assignReadings->readings, 'ambas rutas registran la lectura en el camión');

        self::assertSame(11, $directStore->neumatics[$directIds[0]]->currentMounting()?->equipmentId);
        self::assertSame(11, $assignStore->neumatics[$assignIds[0]]->currentMounting()?->equipmentId);
        self::assertSame(
            $directStore->neumatics[$directIds[0]]->currentMounting()?->position->label(),
            $assignStore->neumatics[$assignIds[0]]->currentMounting()?->position->label(),
        );
    }

    /**
     * @param list<string> $numbers
     * @return array{0: InMemoryNeumatics, 1: InMemoryNeumaticAssembly, 2: RecordingNeumaticReadings, 3: MountNeumatic, 4: AssignNeumaticOnTruck, 5: list<int>}
     */
    private function scenario(array $numbers): array
    {
        $store = new InMemoryNeumatics();
        $store->deposits = [4 => ['company' => 7, 'branch' => 1]];
        $assembly = new InMemoryNeumaticAssembly();
        $assembly->equipment = [
            10 => $this->equipment(10, 1, 'AB123CD · M10', true, false),
            11 => $this->equipment(11, 2, 'CC789DD · SEM-1', false, true),
        ];
        $assembly->tractors = [$this->basicItem(10, 1, 'AB123CD · M10')];
        $assembly->trailers = [10 => [$this->basicItem(11, 2, 'CC789DD · SEM-1')]];
        $readings = new RecordingNeumaticReadings();
        $mount = new MountNeumatic($store, $store, $assembly, $readings, $store, $store);
        $assign = new AssignNeumaticOnTruck($assembly, $assembly, $mount);
        $ids = [];
        foreach ($numbers as $number) {
            $ids[] = $store->add(
                Neumatic::register(7, 1, new NeumaticNumber($number), new DateTimeImmutable('2026-11-01')),
                12,
            );
        }

        return [$store, $assembly, $readings, $mount, $assign, $ids];
    }

    private function depositTire(InMemoryNeumatics $store, int $tireId): void
    {
        (new RegisterDepositMovement($store, $store, $store, $store))
            ->execute($this->operator(), new RegisterDepositMovementCommand('ENTRADA', 4, $tireId, 1, 'PL-1'));
    }

    private function capturedMessage(callable $operation): string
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
        return new ActorContext(12, 7, false, false, ['Operador'], ['neumaticos.operar'], [1, 2]);
    }

    /**
     * @return array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool, tractor: bool, trailer: bool}
     */
    private function equipment(int $id, int $branchId, string $label, bool $tractor, bool $trailer): array
    {
        return $this->basicItem($id, $branchId, $label) + ['tractor' => $tractor, 'trailer' => $trailer];
    }

    /**
     * @return array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}
     */
    private function basicItem(int $id, int $branchId, string $label): array
    {
        return [
            'id' => $id,
            'branchId' => $branchId,
            'label' => $label,
            'plate' => '',
            'code' => $label,
            'kmActual' => null,
            'controlsKm' => true,
        ];
    }
}
