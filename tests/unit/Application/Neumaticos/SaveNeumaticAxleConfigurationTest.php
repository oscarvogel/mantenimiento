<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\SaveNeumaticAxleConfiguration;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\InMemoryNeumaticAssembly;

final class SaveNeumaticAxleConfigurationTest extends TestCase
{
    private InMemoryNeumaticAssembly $assembly;
    private SaveNeumaticAxleConfiguration $useCase;

    protected function setUp(): void
    {
        $this->assembly = new InMemoryNeumaticAssembly();
        $this->assembly->companyId = 7;
        $this->assembly->equipment = [
            10 => $this->equipment(10, 1, 'AB123CD · M10', true, false),
            11 => $this->equipment(11, 1, 'SEM11 · S11', false, true),
            12 => $this->equipment(12, 1, 'MAQ · MAQ1', false, false),
            20 => $this->equipment(20, 2, 'SEM20 · S20', false, true),
        ];
        $this->assembly->branches = [
            ['id' => 1, 'companyId' => 7, 'name' => 'Oberá'],
            ['id' => 2, 'companyId' => 7, 'name' => 'Posadas'],
        ];

        $this->useCase = new SaveNeumaticAxleConfiguration(
            $this->assembly,
            $this->assembly,
            $this->assembly,
            $this->assembly,
        );
    }

    public function testSavesTheLayoutForATractorOrTrailerInOneTransaction(): void
    {
        $layout = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE']);

        $result = $this->useCase->execute($this->operator(), 10, $layout);

        self::assertSame(['equipment' => 'AB123CD · M10', 'axleCount' => 2], $result);
        self::assertSame(['companyId' => 7, 'equipmentId' => 10, 'actorUserId' => 12], [
            'companyId' => $this->assembly->replaces[0]['companyId'],
            'equipmentId' => $this->assembly->replaces[0]['equipmentId'],
            'actorUserId' => $this->assembly->replaces[0]['actorUserId'],
        ]);
        self::assertSame($layout, $this->assembly->layouts[10]);
        self::assertSame(1, $this->assembly->commits);
        self::assertSame(0, $this->assembly->rollbacks);
    }

    public function testReplacesAPreviousConfigurationAndAllowsASemi(): void
    {
        $first = NeumaticAxleLayout::fromAxles([1 => 'DOBLE', 2 => 'DOBLE']);
        $second = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']);

        $this->useCase->execute($this->operator(), 11, $first);
        $result = $this->useCase->execute($this->operator(), 11, $second);

        self::assertSame('SEM11 · S11', $result['equipment']);
        self::assertSame(1, $result['axleCount']);
        self::assertSame($second, $this->assembly->forEquipment(7, 11));
        self::assertCount(2, $this->assembly->replaces);
    }

    public function testRejectsAnUnknownInactiveOrForeignEquipment(): void
    {
        $cases = [
            [0, $this->operator(), 'El equipo no existe, no está activo o no está autorizado.'],
            [99, $this->operator(), 'El equipo no existe, no está activo o no está autorizado.'],
            [12, $this->operator(), 'Solo se pueden configurar los ejes de un camión o un semirremolque.'],
            [20, $this->scopedOperator(), 'El equipo no existe, no está activo o no está autorizado.'],
        ];

        foreach ($cases as [$equipmentId, $actor, $message]) {
            try {
                $this->useCase->execute($actor, $equipmentId, NeumaticAxleLayout::suggested(false));
                self::fail('Aceptó el equipo ' . $equipmentId . '.');
            } catch (DomainException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        self::assertSame([], $this->assembly->replaces);
        self::assertSame([], $this->assembly->layouts);
        self::assertGreaterThan(0, $this->assembly->rollbacks, 'las validaciones corren dentro de la transacción');
        self::assertSame(0, $this->assembly->commits);
    }

    public function testRejectsActorsWithoutTheOperatePermission(): void
    {
        $actors = [
            new ActorContext(13, 7, false, true, [], ['neumaticos.ver'], []),
            new ActorContext(1, null, true, true, [], ['neumaticos.operar'], []),
        ];

        foreach ($actors as $actor) {
            try {
                $this->useCase->execute($actor, 10, NeumaticAxleLayout::suggested(false));
                self::fail('Aceptó un actor sin permiso de operación de empresa.');
            } catch (DomainException $exception) {
                self::assertSame('No tenés permiso para configurar los ejes del armado.', $exception->getMessage());
            }
        }

        self::assertSame([], $this->assembly->replaces);
        self::assertSame(0, $this->assembly->rollbacks, 'el permiso se valida antes de abrir la transacción');
    }

    public function testRejectsAConfigurationThatWouldLeaveAnActiveTireOutsideWithoutDeletingPlacements(): void
    {
        $this->assembly->layouts[10] = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']);
        $this->assembly->placements[10] = [$this->placement('TSA 181917', 4, 'I', 'E')];

        try {
            $this->useCase->execute($this->operator(), 10, NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE']));
            self::fail('Aceptó una configuración que dejaba un neumático fuera.');
        } catch (DomainException $exception) {
            self::assertSame(
                'No se puede guardar: el neumático TSA 181917 está en Eje 4 · izquierdo · exterior y quedaría fuera de la configuración.',
                $exception->getMessage(),
            );
        }

        self::assertSame([], $this->assembly->replaces);
        self::assertSame([1 => 'SIMPLE'], $this->assembly->layouts[10]->axles(), 'la configuración anterior queda intacta');
        self::assertCount(1, $this->assembly->placements[10], 'no se borra ninguna colocación');
        self::assertSame(1, $this->assembly->rollbacks);
    }

    public function testRejectsAPlacementOnASimpleAxleWithAnOuterWheel(): void
    {
        $this->assembly->placements[10] = [$this->placement('TSA 5', 1, 'D', 'E')];

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('No se puede guardar: el neumático TSA 5 está en Eje 1 · derecho · exterior y quedaría fuera de la configuración.');

        $this->useCase->execute($this->operator(), 10, NeumaticAxleLayout::fromAxles([1 => 'SIMPLE']));
    }

    public function testAcceptsTheConfigurationWhenEveryActivePlacementStaysAllowed(): void
    {
        $this->assembly->placements[10] = [
            $this->placement('TSA 1', 1, 'I', 'S'),
            $this->placement('TSA 2', 2, 'D', 'I'),
        ];
        $layout = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE']);

        $result = $this->useCase->execute($this->operator(), 10, $layout);

        self::assertSame(2, $result['axleCount']);
        self::assertSame($layout, $this->assembly->layouts[10]);
        self::assertCount(2, $this->assembly->placements[10]);
        self::assertSame(1, $this->assembly->commits);
        self::assertSame(0, $this->assembly->rollbacks);
    }

    /** @return array<string, mixed> */
    private function placement(string $number, int $axle, string $side, string $slot): array
    {
        return [
            'neumaticoId' => 50,
            'number' => $number,
            'status' => 'NUEVA',
            'axle' => $axle,
            'side' => $side,
            'slot' => $slot,
            'button' => null,
            'mountedAt' => '2026-12-01 08:00:00',
            'mountedKm' => 1000,
        ];
    }

    /** @return array<string, mixed> */
    private function equipment(int $id, int $branchId, string $label, bool $tractor, bool $trailer): array
    {
        [$plate, $code] = explode(' · ', $label);

        return [
            'id' => $id,
            'branchId' => $branchId,
            'label' => $label,
            'plate' => $plate,
            'code' => $code,
            'kmActual' => null,
            'controlsKm' => true,
            'tractor' => $tractor,
            'trailer' => $trailer,
        ];
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }

    private function scopedOperator(): ActorContext
    {
        return new ActorContext(12, 7, false, false, [], ['neumaticos.operar'], [1]);
    }
}
