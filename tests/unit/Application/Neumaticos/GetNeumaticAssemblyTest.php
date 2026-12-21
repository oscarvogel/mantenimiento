<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\GetNeumaticAssembly;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use DomainException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Neumaticos\InMemoryNeumaticAssembly;

final class GetNeumaticAssemblyTest extends TestCase
{
    private InMemoryNeumaticAssembly $assembly;
    private GetNeumaticAssembly $useCase;

    protected function setUp(): void
    {
        $this->assembly = new InMemoryNeumaticAssembly();
        $this->assembly->companyId = 7;
        $this->assembly->branches = [
            ['id' => 1, 'companyId' => 7, 'name' => 'Oberá'],
            ['id' => 2, 'companyId' => 7, 'name' => 'Posadas'],
            ['id' => 9, 'companyId' => 8, 'name' => 'Otra'],
        ];
        $this->assembly->tractors = [
            $this->tractor(10, 1, 'AB123CD · M10', 125_000, true),
            $this->tractor(20, 2, 'ZZ999ZZ · M20', null, true),
            $this->tractor(30, 9, 'AJENO · M30', 10_000, true),
        ];
        $this->assembly->trailers = [
            10 => [
                $this->trailer(11, 1, 'SEM11 · S11'),
                $this->trailer(12, 2, 'SEM12 · S12'),
            ],
            20 => [
                $this->trailer(21, 1, 'SEM21 · S21'),
            ],
        ];
        $this->assembly->available = [
            ['id' => 50, 'number' => 'TSA 100', 'status' => 'NUEVA', 'branchId' => 1, 'branchName' => 'Oberá'],
            ['id' => 51, 'number' => 'TSA 101', 'status' => 'MEDIO_USO', 'branchId' => 2, 'branchName' => 'Posadas'],
            ['id' => 52, 'number' => 'TSA 102', 'status' => 'REPARADO', 'branchId' => 9, 'branchName' => 'Otra'],
        ];
        $this->assembly->placements[10] = [
            [
                'neumaticoId' => 60,
                'number' => 'TSA 200',
                'status' => 'NUEVA',
                'axle' => 2,
                'side' => 'I',
                'slot' => 'E',
                'button' => 'b4',
                'mountedAt' => '2026-12-01 08:00:00',
                'mountedKm' => 120_000,
            ],
            [
                'neumaticoId' => 61,
                'number' => 'TSA 201',
                'status' => 'MEDIO_USO',
                'axle' => 4,
                'side' => 'I',
                'slot' => 'E',
                'button' => null,
                'mountedAt' => '2026-12-02 08:00:00',
                'mountedKm' => 121_000,
            ],
        ];

        $this->useCase = new GetNeumaticAssembly(
            $this->assembly,
            $this->assembly,
            $this->assembly,
            $this->assembly,
        );
    }

    public function testWithoutAChosenTruckListsTheScopedTractorsAndNoUnits(): void
    {
        $result = $this->useCase->execute($this->viewer(), null);

        self::assertSame([10, 20], array_column($result['camiones'], 'id'));
        self::assertNull($result['selectedTractorId']);
        self::assertSame([], $result['unidades']);
        self::assertSame([], $result['disponibles']);
        self::assertFalse($result['canOperate']);
    }

    public function testAViewerCannotReadWithoutThePermissionNorCanTheGlobalSuperAdmin(): void
    {
        $actors = [
            new ActorContext(12, 7, false, true, [], ['viajes.ver'], []),
            new ActorContext(1, null, true, true, [], ['neumaticos.ver'], []),
        ];

        foreach ($actors as $actor) {
            try {
                $this->useCase->execute($actor, 10);
                self::fail('Aceptó un actor sin permiso de empresa.');
            } catch (DomainException $exception) {
                self::assertSame('No tenés permiso para ver neumáticos.', $exception->getMessage());
            }
        }
    }

    public function testAChosenTruckOutsideTheActorScopeIsRejectedWithoutLeakingData(): void
    {
        $scoped = new ActorContext(12, 7, false, false, [], ['neumaticos.ver'], [1]);
        foreach ([20, 30, 999, 0] as $tractorId) {
            try {
                $this->useCase->execute($scoped, $tractorId);
                self::fail('Aceptó el camión ' . $tractorId . '.');
            } catch (DomainException $exception) {
                self::assertSame('El camión no existe, no está activo o no está autorizado.', $exception->getMessage());
            }
        }
    }

    public function testBuildsTheTruckAndItsTrailersWithConfiguredSuggestedLayoutsPositionsAndAvailableTires(): void
    {
        $this->assembly->layouts[10] = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE']);
        $this->assembly->layouts[12] = NeumaticAxleLayout::fromAxles([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE', 4 => 'DOBLE']);

        $result = $this->useCase->execute($this->viewer(), 10);

        self::assertSame(10, $result['selectedTractorId']);
        self::assertSame([10, 20], array_column($result['camiones'], 'id'));
        self::assertSame([10, 11, 12], array_column($result['unidades'], 'id'));
        self::assertSame([false, true, true], array_column($result['unidades'], 'isTrailer'));

        $truck = $result['unidades'][0];
        self::assertSame('AB123CD · M10', $truck['label']);
        self::assertSame('Oberá', $truck['branchName']);
        self::assertSame(125_000, $truck['kmActual']);
        self::assertTrue($truck['controlsKm']);
        self::assertTrue($truck['configured']);
        self::assertSame([1 => 'SIMPLE', 2 => 'DOBLE'], $truck['layout']);

        $suggestedTrailer = $result['unidades'][1];
        self::assertSame('SEM11 · S11', $suggestedTrailer['label']);
        self::assertSame('Oberá', $suggestedTrailer['branchName']);
        self::assertNull($suggestedTrailer['kmActual']);
        self::assertTrue($suggestedTrailer['controlsKm']);
        self::assertFalse($suggestedTrailer['configured']);
        self::assertSame([1 => 'DOBLE', 2 => 'DOBLE', 3 => 'DOBLE'], $suggestedTrailer['layout']);

        $configuredTrailer = $result['unidades'][2];
        self::assertSame('Posadas', $configuredTrailer['branchName']);
        self::assertTrue($configuredTrailer['configured']);
        self::assertSame([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE', 4 => 'DOBLE'], $configuredTrailer['layout']);

        $truckPositions = $truck['positions'];
        self::assertCount(7, $truckPositions, '6 posiciones de la configuración (1 simple + 2 doble) + 1 ocupante fuera');

        $occupied = $this->position($truckPositions, 2, 'I', 'E');
        self::assertTrue($occupied['withinLayout']);
        self::assertFalse($occupied['outsideLayout']);
        self::assertTrue($occupied['occupied']);
        self::assertSame('Eje 2 · izquierdo · exterior · botón B4', $occupied['label']);
        self::assertSame(['id' => 60, 'number' => 'TSA 200', 'status' => 'NUEVA', 'statusLabel' => 'Nueva'], $occupied['tire']);

        $free = $this->position($truckPositions, 1, 'D', 'S');
        self::assertTrue($free['withinLayout']);
        self::assertFalse($free['occupied']);
        self::assertNull($free['tire']);
        self::assertSame('Eje 1 · derecho · simple', $free['label']);

        $outside = $this->position($truckPositions, 4, 'I', 'E');
        self::assertFalse($outside['withinLayout']);
        self::assertTrue($outside['outsideLayout']);
        self::assertTrue($outside['occupied']);
        self::assertSame('TSA 201', $outside['tire']['number']);
        self::assertSame('1/2 uso', $outside['tire']['statusLabel']);

        self::assertCount(12, $suggestedTrailer['positions'], 'semi sugerido: 3 ejes dobles');
        self::assertCount(0, $this->filterPositions($suggestedTrailer['positions'], true), 'sin ocupantes');

        self::assertSame([50, 51], array_column($result['disponibles'], 'id'));
        self::assertSame('Nueva', $result['disponibles'][0]['statusLabel']);
        self::assertSame('Oberá', $result['disponibles'][0]['branchName']);
        self::assertSame('1/2 uso', $result['disponibles'][1]['statusLabel']);
    }

    public function testSemiWithoutKmControlRegistersTheReadingFromTheTruck(): void
    {
        $this->assembly->trailers[10][0] = $this->trailer(11, 1, 'SEM11 · S11', false);

        $result = $this->useCase->execute($this->viewer(), 10);

        $truck = $result['unidades'][0];
        self::assertTrue($truck['controlsKm']);
        self::assertTrue($truck['canRegisterReading']);
        self::assertFalse($truck['readingFromTractor']);
        self::assertSame(125_000, $truck['readingKm']);

        $semi = $result['unidades'][1];
        self::assertSame(11, $semi['id']);
        self::assertFalse($semi['controlsKm']);
        self::assertNull($semi['kmActual']);
        self::assertTrue($semi['canRegisterReading']);
        self::assertTrue($semi['readingFromTractor']);
        self::assertSame(125_000, $semi['readingKm'], 'el km precargado es el actual del camión');
    }

    public function testTractorWithoutKmControlCannotRegisterReadings(): void
    {
        $this->assembly->tractors[0]['controlsKm'] = false;
        $this->assembly->tractors[0]['kmActual'] = null;
        $this->assembly->trailers[10][0] = $this->trailer(11, 1, 'SEM11 · S11', false);

        $result = $this->useCase->execute($this->viewer(), 10);

        $truck = $result['unidades'][0];
        self::assertSame(10, $truck['id']);
        self::assertFalse($truck['controlsKm']);
        self::assertFalse($truck['canRegisterReading']);
        self::assertFalse($truck['readingFromTractor']);
        self::assertNull($truck['readingKm']);

        $semi = $result['unidades'][1];
        self::assertFalse($semi['controlsKm']);
        self::assertFalse($semi['canRegisterReading']);
        self::assertFalse($semi['readingFromTractor']);
        self::assertNull($semi['readingKm']);
    }

    public function testScopedActorOnlySeesItsBranchesTiresAndTrailers(): void
    {
        $scoped = new ActorContext(12, 7, false, false, [], ['neumaticos.ver'], [1]);

        $result = $this->useCase->execute($scoped, 10);

        self::assertSame([10], array_column($result['camiones'], 'id'));
        self::assertSame([10, 11], array_column($result['unidades'], 'id'));
        self::assertSame([50], array_column($result['disponibles'], 'id'));
    }

    public function testAnOperatorHasTheOperateFlagAndCanRead(): void
    {
        $operator = new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);

        $result = $this->useCase->execute($operator, 10);

        self::assertTrue($result['canOperate']);
        self::assertSame(10, $result['selectedTractorId']);
    }

    /** @param list<array<string, mixed>> $positions @return array<string, mixed> */
    private function position(array $positions, int $axle, string $side, string $slot): array
    {
        foreach ($positions as $position) {
            if ($position['eje'] === $axle && $position['lado'] === $side && $position['lugar'] === $slot) {
                return $position;
            }
        }

        self::fail(sprintf('No estaba la posición %d %s %s.', $axle, $side, $slot));
    }

    /**
     * @param list<array<string, mixed>> $positions
     * @return list<array<string, mixed>>
     */
    private function filterPositions(array $positions, bool $occupied): array
    {
        return array_values(array_filter(
            $positions,
            static fn (array $position): bool => $position['occupied'] === $occupied,
        ));
    }

    /** @return array<string, mixed> */
    private function tractor(int $id, int $branchId, string $label, ?int $km, bool $controlsKm): array
    {
        return [
            'id' => $id,
            'branchId' => $branchId,
            'label' => $label,
            'plate' => explode(' · ', $label)[0],
            'code' => explode(' · ', $label)[1],
            'kmActual' => $km,
            'controlsKm' => $controlsKm,
        ];
    }

    /** @return array<string, mixed> */
    private function trailer(int $id, int $branchId, string $label, bool $controlsKm = true): array
    {
        return $this->tractor($id, $branchId, $label, null, $controlsKm);
    }

    private function viewer(): ActorContext
    {
        return new ActorContext(13, 7, false, false, [], ['neumaticos.ver'], [1, 2]);
    }
}
