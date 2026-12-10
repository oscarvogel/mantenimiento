<?php

declare(strict_types=1);

use App\Domain\WorkOrders\OrderCostClosureInput;
use PHPUnit\Framework\TestCase;

final class OrderCostClosureInputTest extends TestCase
{
    public function testDescartaLasFilasVaciasQueDejaElFormulario(): void
    {
        $rows = OrderCostClosureInput::normalizeRows([
            ['concepto_id' => '', 'nombre' => '', 'cantidad' => '1', 'importe_unitario' => '0'],
            ['concepto_id' => '7', 'nombre' => 'Filtro', 'cantidad' => '2', 'importe_unitario' => '1500'],
        ], true);

        self::assertCount(1, $rows);
        self::assertSame('7', $rows[0]['concepto_id']);
        self::assertSame('2', $rows[0]['cantidad']);
    }

    public function testSinPermisoNoSeAceptanConceptos(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');

        OrderCostClosureInput::normalizeRows([['concepto_id' => '7', 'nombre' => 'Filtro']], false);
    }

    public function testSinFilasNoSeExigePermiso(): void
    {
        self::assertSame([], OrderCostClosureInput::normalizeRows(null, false));
        self::assertSame([], OrderCostClosureInput::normalizeRows([], false));
    }

    public function testRechazaUnDetalleQueNoEsLista(): void
    {
        $this->expectException(DomainException::class);

        OrderCostClosureInput::normalizeRows('no es una lista', true);
    }

    public function testRechazaDemasiadasFilas(): void
    {
        $rows = array_fill(0, OrderCostClosureInput::MAX_ROWS + 1, ['concepto_id' => '7', 'nombre' => 'Filtro']);

        $this->expectException(DomainException::class);
        OrderCostClosureInput::normalizeRows($rows, true);
    }

    public function testElMotivoTieneMinimoYMaximo(): void
    {
        self::assertNull(OrderCostClosureInput::withoutAmountReason('   '));
        self::assertSame('Sin costo', OrderCostClosureInput::withoutAmountReason(' Sin costo '));

        $this->expectException(DomainException::class);
        OrderCostClosureInput::withoutAmountReason('cero');
    }

    public function testNoAdmiteCerrarConUnCeroMudoCuandoElCatalogoEstaHabilitado(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('sin costo');

        OrderCostClosureInput::assertNotSilentlyZero(true, false, false, null);
    }

    public function testAlcanzaConConceptosOConImportesOConMotivo(): void
    {
        OrderCostClosureInput::assertNotSilentlyZero(true, true, false, null);
        OrderCostClosureInput::assertNotSilentlyZero(true, false, true, null);
        OrderCostClosureInput::assertNotSilentlyZero(true, false, false, 'Trabajo en garantía');

        // Sin el catálogo habilitado el cierre se comporta como siempre.
        OrderCostClosureInput::assertNotSilentlyZero(false, false, false, null);

        $this->expectNotToPerformAssertions();
    }
}
