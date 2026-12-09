<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\GomeriaOrderResult;
use App\Application\Neumaticos\LaunchGomeriaOrderCommand;
use App\Application\Neumaticos\NeumaticDetachment;
use App\Application\Neumaticos\Port\GomeriaOrderLauncher;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Application\Neumaticos\SendNeumaticToGomeria;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Domain\Neumaticos\NeumaticStatus;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Neumaticos\InMemoryNeumatics;

/**
 * Envío a gomería con dobles solo en los puertos: extracción, lectura, cambio
 * de estado y apertura de la OT en una sola transacción.
 */
final class SendNeumaticToGomeriaTest extends TestCase
{
    private InMemoryNeumatics $store;
    private RecordingNeumaticReadings $readings;
    private RecordingGomeriaOrderLauncher $launcher;
    private int $tireId;

    protected function setUp(): void
    {
        $this->store = new InMemoryNeumatics();
        $this->readings = new RecordingNeumaticReadings();
        $this->launcher = new RecordingGomeriaOrderLauncher();
        $this->tireId = $this->store->add(
            Neumatic::register(7, 1, new NeumaticNumber('TSA 1'), new DateTimeImmutable('2026-11-01')),
            12,
        );
    }

    public function testAMountedTireIsExtractedRecordedAndSentInOneStep(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');

        $result = $this->send()->execute(
            $this->operator(),
            $this->tireId,
            'Pinchadura en ruta',
            112_500,
            new DateTimeImmutable('2026-11-20 17:00'),
        );

        $tire = $this->store->neumatics[$this->tireId];
        self::assertFalse($tire->isMounted());
        self::assertSame(NeumaticStatus::IN_REPAIR, $tire->status());
        self::assertSame('Pinchadura en ruta', $tire->statusLog()[array_key_last($tire->statusLog())]->reason);
        self::assertSame(['workOrderId' => 91, 'workOrderNumber' => '2026-000091'], $result);

        self::assertCount(1, $this->readings->readings);
        self::assertSame(10, $this->readings->readings[0]['equipment']);
        self::assertSame(112_500, $this->readings->readings[0]['km']);
        self::assertSame('Neumático TSA 1 extraído para gomería: Eje 2 · derecho · interior', $this->readings->readings[0]['reference']);

        self::assertCount(1, $this->launcher->commands);
        $command = $this->launcher->commands[0];
        self::assertSame(7, $command->companyId);
        self::assertSame(1, $command->branchId);
        self::assertSame(10, $command->equipmentId);
        self::assertSame($this->tireId, $command->neumaticId);
        self::assertSame('Pinchadura en ruta', $command->reason);
        self::assertSame(112_500, $command->kilometers);
        self::assertSame(1, $this->store->commits);
    }

    public function testAnExtractedTireUsesTheLastRemovalWithoutANewReading(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');
        $this->remove(112_500, '2026-11-20 17:00');

        $this->send()->execute($this->operator(), $this->tireId, 'Corte lateral');

        self::assertSame([], $this->readings->readings);
        self::assertCount(1, $this->launcher->commands);
        self::assertSame(10, $this->launcher->commands[0]->equipmentId);
        self::assertSame(112_500, $this->launcher->commands[0]->kilometers);
        self::assertSame(NeumaticStatus::IN_REPAIR, $this->store->neumatics[$this->tireId]->status());
    }

    public function testATireThatWasNeverMountedCannotBeSent(): void
    {
        try {
            $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura');
            self::fail('El envío siguió sin un equipo al que asignar la orden.');
        } catch (DomainException $exception) {
            self::assertSame('El neumático nunca estuvo colocado en un equipo: no hay a qué equipo asignar la orden de gomería.', $exception->getMessage());
        }

        self::assertSame(1, $this->store->rollbacks);
        self::assertSame(0, $this->store->commits);
        self::assertCount(0, $this->launcher->commands);
    }

    public function testAStatusThatCannotEnterRepairLeavesNothingPersisted(): void
    {
        $id = $this->store->add(
            Neumatic::register(7, 1, new NeumaticNumber('TSA 2'), new DateTimeImmutable('2026-11-01'), initialStatus: NeumaticStatus::REPAIRED),
            12,
        );
        $this->mount(100_000, '2026-11-02 08:00', $id);
        $this->remove(112_500, '2026-11-20 17:00', $id);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no puede pasar a "En reparación"');

        try {
            $this->send()->execute($this->operator(), $id, 'Pinchadura');
        } finally {
            self::assertSame(1, $this->store->rollbacks);
            self::assertCount(0, $this->launcher->commands);
        }
    }

    public function testAFailedOrderRollsBackTheExtractionAndTheStatusChange(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');
        $this->launcher->fails = true;

        try {
            $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura en ruta', 112_500);
            self::fail('El envío siguió aunque la OT no se pudo abrir.');
        } catch (RuntimeException) {
        }

        $tire = $this->store->neumatics[$this->tireId];
        self::assertTrue($tire->isMounted());
        self::assertSame(NeumaticStatus::NEW, $tire->status());
        self::assertSame(1, $this->store->rollbacks);
        self::assertSame(0, $this->store->commits);
    }

    public function testAMountedTireRequiresTheEquipmentKilometers(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Indicá el kilometraje del equipo al enviar el neumático a gomería.');

        $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura en ruta');
    }

    public function testAnEmptyReasonIsRejected(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Indicá el motivo del envío a gomería.');

        $this->send()->execute($this->operator(), $this->tireId, '   ', 112_500);
    }

    public function testAFutureDateIsRejected(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El envío a gomería no puede tener fecha futura.');

        $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura', 112_500, new DateTimeImmutable('2026-12-01'));
    }

    public function testATireOfAnotherCompanyIsNotFound(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El neumático solicitado no existe o no está autorizado.');

        $this->send()->execute(
            new ActorContext(12, 8, false, true, [], ['neumaticos.operar'], []),
            $this->tireId,
            'Pinchadura',
            112_500,
        );
    }

    public function testAViewerCannotSendTiresToTheShop(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No tenés permiso para enviar neumáticos a gomería.');

        $this->send()->execute(
            new ActorContext(12, 7, false, true, [], ['neumaticos.ver'], []),
            $this->tireId,
            'Pinchadura',
            1_000,
        );
    }

    public function testAnEquipmentWithoutKilometerControlShowsTheMeasurementError(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');
        $this->readings->failure = 'El tipo de equipo no controla kilometraje.';

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El tipo de equipo no controla kilometraje.');

        try {
            $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura', 112_500);
        } finally {
            self::assertSame(1, $this->store->rollbacks);
            self::assertCount(0, $this->launcher->commands);
        }
    }

    public function testSendingTheSameTireTwiceFailsOnTheSecondSend(): void
    {
        $this->mount(100_000, '2026-11-02 08:00');
        $this->send()->execute($this->operator(), $this->tireId, 'Pinchadura', 112_500);

        try {
            $this->send()->execute($this->operator(), $this->tireId, 'Otra pinchadura');
            self::fail('El segundo envío de un neumático en reparación fue aceptado.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('no puede pasar a "En reparación"', $exception->getMessage());
        }

        self::assertCount(1, $this->launcher->commands);
    }

    private function send(): SendNeumaticToGomeria
    {
        return new SendNeumaticToGomeria(
            $this->store,
            new NeumaticDetachment($this->readings),
            $this->store,
            $this->store,
            $this->launcher,
        );
    }

    private function mount(int $kilometers, string $at, ?int $id = null): void
    {
        $tire = $this->store->neumatics[$id ?? $this->tireId];
        $tire->mount(10, new NeumaticPosition(2, 'D', 'I'), new DateTimeImmutable($at), $kilometers);
        $this->store->save($tire, 12);
    }

    private function remove(int $kilometers, string $at, ?int $id = null): void
    {
        $tire = $this->store->neumatics[$id ?? $this->tireId];
        $tire->remove(new DateTimeImmutable($at), $kilometers);
        $this->store->save($tire, 12);
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }
}

final class RecordingGomeriaOrderLauncher implements GomeriaOrderLauncher
{
    /** @var list<LaunchGomeriaOrderCommand> */
    public array $commands = [];

    public bool $fails = false;

    public function launch(ActorContext $actor, LaunchGomeriaOrderCommand $command): GomeriaOrderResult
    {
        $this->commands[] = $command;
        if ($this->fails) {
            throw new RuntimeException('WorkOrders no pudo abrir la OT.');
        }

        return new GomeriaOrderResult(91, '2026-000091');
    }
}

final class RecordingNeumaticReadings implements NeumaticReadingRecorder
{
    /** @var list<array{equipment:int, at:string, km:int, reference:string}> */
    public array $readings = [];

    public ?string $failure = null;

    public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        if ($this->failure !== null) {
            throw new DomainException($this->failure);
        }
        $this->readings[] = [
            'equipment' => $equipmentId,
            'at' => $at->format('Y-m-d H:i'),
            'km' => $kilometers,
            'reference' => $reference,
        ];
    }
}
