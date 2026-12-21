<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Neumaticos;

use App\Domain\Neumaticos\NeumaticAxleLayout;
use App\Domain\Neumaticos\NeumaticPosition;
use DomainException;
use PHPUnit\Framework\TestCase;

final class NeumaticAxleLayoutTest extends TestCase
{
    public function testSuggestsTheAgreedLayoutForATractor(): void
    {
        $layout = NeumaticAxleLayout::suggested(false);

        self::assertSame(
            [1 => NeumaticAxleLayout::SIMPLE, 2 => NeumaticAxleLayout::DOBLE, 3 => NeumaticAxleLayout::DOBLE],
            $layout->axles(),
        );
        self::assertSame(3, $layout->axleCount());
    }

    public function testSuggestsTheAgreedLayoutForATrailer(): void
    {
        $layout = NeumaticAxleLayout::suggested(true);

        self::assertSame(
            [1 => NeumaticAxleLayout::DOBLE, 2 => NeumaticAxleLayout::DOBLE, 3 => NeumaticAxleLayout::DOBLE],
            $layout->axles(),
        );
        self::assertSame(3, $layout->axleCount());
    }

    public function testNormalizesAxleKeysAndTypeNames(): void
    {
        $layout = NeumaticAxleLayout::fromAxles(['1' => ' simple ', '2' => 'doble']);

        self::assertSame([1 => 'SIMPLE', 2 => 'DOBLE'], $layout->axles());
        self::assertSame($layout->axles(), NeumaticAxleLayout::fromCount(2, [1 => 'SIMPLE', 2 => 'DOBLE'])->axles());
    }

    public function testAcceptsUpToTenContiguousAxles(): void
    {
        $axles = [];
        for ($axle = 1; $axle <= 10; $axle++) {
            $axles[$axle] = 'DOBLE';
        }

        $layout = NeumaticAxleLayout::fromAxles($axles);

        self::assertSame(10, $layout->axleCount());
        self::assertSame(10, NeumaticAxleLayout::MAX_AXLES);
    }

    public function testRejectsEmptyGappedDuplicateOrInvalidAxles(): void
    {
        $cases = [
            'vacía' => [[], 'La configuración de ejes necesita al menos un eje.'],
            'más de diez' => [array_fill(1, 11, 'DOBLE'), 'Un equipo no puede tener más de 10 ejes.'],
            'hueco' => [[1 => 'SIMPLE', 3 => 'DOBLE'], 'Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.'],
            'cero' => [[0 => 'SIMPLE'], 'Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.'],
            'duplicado' => [['1' => 'SIMPLE', ' 1' => 'DOBLE'], 'Los ejes tienen que numerarse del 1 al N sin huecos ni repetidos.'],
            'sin tipo' => [[1 => ''], 'Falta indicar si el eje 1 es simple o doble.'],
            'tipo no texto' => [[1 => null], 'Falta indicar si el eje 1 es simple o doble.'],
            'tipo inválido' => [[1 => 'TRIPLE'], 'El tipo del eje 1 no es válido: usá SIMPLE o DOBLE.'],
        ];

        foreach ($cases as $name => [$axles, $message]) {
            try {
                NeumaticAxleLayout::fromAxles($axles);
                self::fail('Aceptó ejes ' . $name . '.');
            } catch (DomainException $exception) {
                self::assertSame($message, $exception->getMessage(), $name);
            }
        }
    }

    public function testFromCountValidatesTheCountAndMissingTypes(): void
    {
        foreach ([0 => 'La configuración de ejes necesita al menos un eje.', 11 => 'Un equipo no puede tener más de 10 ejes.'] as $count => $message) {
            try {
                NeumaticAxleLayout::fromCount($count, []);
                self::fail('Aceptó ' . $count . ' ejes.');
            } catch (DomainException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Falta indicar si el eje 2 es simple o doble.');

        NeumaticAxleLayout::fromCount(2, [1 => 'SIMPLE']);
    }

    public function testAllowsOnlyTheSingleWheelOnASimpleAxleAndOuterInnerOnADoubleAxle(): void
    {
        $layout = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE']);

        self::assertTrue($layout->allows(new NeumaticPosition(1, 'I', 'S')));
        self::assertTrue($layout->allows(new NeumaticPosition(1, 'D', 'S')));
        self::assertFalse($layout->allows(new NeumaticPosition(1, 'I', 'E')));
        self::assertFalse($layout->allows(new NeumaticPosition(1, 'D', 'I')));
        self::assertTrue($layout->allows(new NeumaticPosition(2, 'I', 'E')));
        self::assertTrue($layout->allows(new NeumaticPosition(2, 'D', 'I')));
        self::assertFalse($layout->allows(new NeumaticPosition(2, 'I', 'S')));
        self::assertFalse($layout->allows(new NeumaticPosition(3, 'I', 'E')));
    }

    public function testTheButtonDoesNotChangeWhetherAPositionIsAllowed(): void
    {
        $layout = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE']);

        self::assertTrue($layout->allows(new NeumaticPosition(1, 'I', 'S', 'B4')));
        self::assertFalse($layout->allows(new NeumaticPosition(1, 'I', 'E', 'B4')));
        self::assertTrue($layout->allows(new NeumaticPosition(2, 'D', 'I', 'B5')));
    }

    public function testPositionsEnumerateEachAxleSideAndWheelWithHumanLabels(): void
    {
        $tractor = NeumaticAxleLayout::suggested(false);
        $positions = $tractor->positions();

        self::assertCount(10, $positions, 'eje 1 simple (2) + ejes 2 y 3 dobles (4+4)');
        $labels = array_map(static fn (NeumaticPosition $position): string => $position->label(), $positions);
        self::assertSame('Eje 1 · izquierdo · simple', $labels[0]);
        self::assertSame('Eje 1 · derecho · simple', $labels[1]);
        self::assertSame('Eje 2 · izquierdo · exterior', $labels[2]);
        self::assertSame('Eje 2 · izquierdo · interior', $labels[3]);
        self::assertSame('Eje 2 · derecho · exterior', $labels[4]);
        self::assertSame('Eje 2 · derecho · interior', $labels[5]);
        self::assertContains('Eje 3 · derecho · interior', $labels);
        self::assertNotContains('Eje 1 · izquierdo · exterior', $labels);

        $trailer = NeumaticAxleLayout::suggested(true);
        $trailerPositions = $trailer->positions();
        self::assertCount(12, $trailerPositions, 'tres ejes dobles (4+4+4)');
        $trailerLabels = array_map(static fn (NeumaticPosition $position): string => $position->label(), $trailerPositions);
        self::assertContains('Eje 1 · izquierdo · exterior', $trailerLabels);
        self::assertContains('Eje 3 · derecho · interior', $trailerLabels);
        self::assertNotContains('Eje 1 · izquierdo · simple', $trailerLabels);
    }
}
