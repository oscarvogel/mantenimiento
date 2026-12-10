<?php

declare(strict_types=1);

use App\Application\WorkOrders\OrderCostLinesResolver;
use App\Application\WorkOrders\Port\CostConceptCatalog;
use App\Domain\WorkOrders\OrderCostLine;
use PHPUnit\Framework\TestCase;

final class OrderCostLinesResolverTest extends TestCase
{
    public function testTomaNombreYCategoriaDelCatalogoYNoDelFormulario(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([
            7 => ['nombre' => 'Filtro de aceite', 'categoria' => 'REPUESTO', 'importe_unitario' => '1500.5000', 'permite_editar_importe' => true, 'activo' => true],
        ]));

        $lines = $resolver->resolve(3, [[
            'concepto_id' => '7',
            'nombre' => 'Nombre mentiroso',
            'categoria' => 'MANO_OBRA',
            'cantidad' => '2',
            'importe_unitario' => '1500.50',
        ]]);

        self::assertCount(1, $lines);
        self::assertSame('Filtro de aceite', $lines[0]->name);
        self::assertSame(OrderCostLine::CATEGORIA_REPUESTOS, $lines[0]->category);
        self::assertSame('3001.00', $lines[0]->amount);
        self::assertSame(OrderCostLine::ORIGEN_LISTA, $lines[0]->priceOrigin);
    }

    public function testRechazaUnConceptoDeOtraEmpresa(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([]));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no existe en la empresa');

        $resolver->resolve(3, [['concepto_id' => '99', 'cantidad' => '1', 'importe_unitario' => '10']]);
    }

    public function testRechazaUnConceptoInactivo(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([
            7 => ['nombre' => 'Filtro', 'categoria' => 'REPUESTO', 'importe_unitario' => '100.0000', 'permite_editar_importe' => true, 'activo' => false],
        ]));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('inactivo');

        $resolver->resolve(3, [['concepto_id' => '7', 'cantidad' => '1', 'importe_unitario' => '100']]);
    }

    public function testRechazaCambiarElImporteDeUnConceptoQueNoLoPermite(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([
            7 => ['nombre' => 'Service fijo', 'categoria' => 'MANO_OBRA', 'importe_unitario' => '10000.0000', 'permite_editar_importe' => false, 'activo' => true],
        ]));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no permite modificar su importe');

        $resolver->resolve(3, [['concepto_id' => '7', 'cantidad' => '1', 'importe_unitario' => '9000']]);
    }

    public function testUnaLineaSinConceptoEsUnImporteInformado(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([]));

        $lines = $resolver->resolve(3, [[
            'concepto_id' => '',
            'nombre' => 'Flete a taller',
            'categoria' => 'OTRO',
            'cantidad' => '1',
            'importe_unitario' => '25000',
        ]]);

        self::assertNull($lines[0]->conceptId);
        self::assertSame(OrderCostLine::ORIGEN_INFORMADO, $lines[0]->priceOrigin);
        self::assertSame('25000.00', $lines[0]->amount);
    }

    public function testRechazaUnConceptoConIdInvalido(): void
    {
        $resolver = new OrderCostLinesResolver($this->catalog([]));

        $this->expectException(DomainException::class);

        $resolver->resolve(3, [['concepto_id' => 'abc', 'cantidad' => '1', 'importe_unitario' => '10']]);
    }

    /**
     * @param array<int,array<string,mixed>> $concepts
     */
    private function catalog(array $concepts): CostConceptCatalog
    {
        return new class($concepts) implements CostConceptCatalog {
            /** @param array<int,array<string,mixed>> $concepts */
            public function __construct(private readonly array $concepts)
            {
            }

            public function list(int $companyId, bool $onlyActive = true): array
            {
                return array_values($this->concepts);
            }

            public function find(int $companyId, int $conceptId): ?array
            {
                return $this->concepts[$conceptId] ?? null;
            }

            public function findMany(int $companyId, array $conceptIds): array
            {
                $found = [];
                foreach ($conceptIds as $id) {
                    if (isset($this->concepts[$id])) {
                        $found[$id] = $this->concepts[$id] + ['id' => $id, 'unidad' => 'UNIDAD'];
                    }
                }

                return $found;
            }

            public function create(int $companyId, int $actorUserId, array $data): int
            {
                return 0;
            }

            public function update(int $companyId, int $conceptId, int $actorUserId, array $data): void
            {
            }

            public function setActive(int $companyId, int $conceptId, int $actorUserId, bool $active): void
            {
            }

            public function template(int $companyId, int $serviceTypeId): array
            {
                return [];
            }

            public function replaceTemplate(int $companyId, int $serviceTypeId, array $lines): void
            {
            }
        };
    }
}
