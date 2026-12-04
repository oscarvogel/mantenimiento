<?php

declare(strict_types=1);

use App\Domain\WorkOrders\MaintenanceCostSummary;
use App\Domain\WorkOrders\WorkOrderMaintenanceCost;
use PHPUnit\Framework\TestCase;

final class MaintenanceCostSummaryTest extends TestCase
{
    public function testCeroAmbiguoNoSePresentaComoCostoCero(): void
    {
        $cost = $this->cost(['costo_total' => 0, 'costo_mano_obra' => 0, 'costo_repuestos' => 0, 'otros_costos' => 0]);

        self::assertNull($cost->amountArs);
        self::assertTrue($cost->ambiguousZero);
        self::assertSame(WorkOrderMaintenanceCost::CALIDAD_SIN_MONTO, $cost->quality);

        $summary = MaintenanceCostSummary::aggregate([$cost], true);
        self::assertNull($summary['cost'], 'Todas las OT sin monto no pueden sumar cero.');
        self::assertSame(1, $summary['orders_without_amount']);
        self::assertTrue($summary['all_without_amount']);
        self::assertTrue($summary['is_partial']);
    }

    public function testMonedaExtranjeraSinImporteArsNoSeConvierte(): void
    {
        $cost = $this->cost([
            'costo_total' => 100,
            'otros_costos' => 100,
            'moneda_original' => 'BRL',
            'importe_original' => 100,
            'importe_ars' => null,
        ]);

        self::assertNull($cost->amountArs);
        self::assertTrue($cost->missingConversion);
        self::assertSame(WorkOrderMaintenanceCost::CALIDAD_SIN_CONVERSION, $cost->quality);

        $summary = MaintenanceCostSummary::aggregate([$cost], true);
        self::assertNull($summary['cost']);
        self::assertSame(1, $summary['orders_without_conversion']);
        self::assertSame(0, $summary['orders_without_amount']);
        self::assertTrue($summary['is_partial']);
    }

    public function testUsaElImporteArsCongeladoYNoParteRepuestosEnMonedaExtranjera(): void
    {
        $cost = $this->cost([
            'costo_total' => 100,
            'otros_costos' => 100,
            'moneda_original' => 'BRL',
            'importe_original' => 100,
            'tipo_cambio_ars' => 350,
            'importe_ars' => 35000,
        ]);

        self::assertSame(35000.0, $cost->amountArs);
        self::assertNull($cost->partsArs);
        self::assertNull($cost->amountWithoutPartsArs);

        $included = MaintenanceCostSummary::aggregate([$cost], true);
        self::assertSame(35000.0, $included['cost']);
        self::assertFalse($included['is_partial']);

        $excluded = MaintenanceCostSummary::aggregate([$cost], false);
        self::assertSame(35000.0, $excluded['cost'], 'No se estima un repuesto inexistente.');
        self::assertSame(1, $excluded['orders_without_parts_breakdown']);
        self::assertTrue($excluded['is_partial']);
    }

    public function testRestaSoloLosRepuestosIdentificables(): void
    {
        $cost = $this->cost([
            'costo_total' => 1000,
            'costo_mano_obra' => 600,
            'costo_repuestos' => 300,
            'otros_costos' => 100,
        ]);

        self::assertSame(300.0, $cost->partsArs);
        self::assertSame(700.0, $cost->amountWithoutPartsArs);

        $included = MaintenanceCostSummary::aggregate([$cost], true);
        self::assertSame(1000.0, $included['cost']);
        self::assertFalse($included['is_partial']);

        $excluded = MaintenanceCostSummary::aggregate([$cost], false);
        self::assertSame(700.0, $excluded['cost']);
        self::assertSame(300.0, $excluded['parts_identified']);
        self::assertFalse($excluded['is_partial']);
    }

    public function testSinDesgloseMantieneElTotalYDeclaraElMargenParcial(): void
    {
        $cost = $this->cost([
            'costo_total' => 1000,
            'costo_mano_obra' => 0,
            'costo_repuestos' => 0,
            'otros_costos' => 0,
        ]);

        self::assertSame(1000.0, $cost->amountArs);
        self::assertNull($cost->partsArs);
        self::assertNull($cost->amountWithoutPartsArs);

        $excluded = MaintenanceCostSummary::aggregate([$cost], false);
        self::assertSame(1000.0, $excluded['cost']);
        self::assertSame(1, $excluded['orders_without_parts_breakdown']);
        self::assertTrue($excluded['is_partial']);
        self::assertSame('SIN_DESGLOSE', $excluded['reasons'][0]['key']);
    }

    public function testSeparaPreventivoYCorrectivo(): void
    {
        $preventive = $this->cost([
            'origen' => 'PREVENTIVO_VENCIDO',
            'costo_total' => 1000,
            'costo_mano_obra' => 600,
            'costo_repuestos' => 300,
            'otros_costos' => 100,
        ]);
        $corrective = $this->cost([
            'origen' => 'CORRECTIVO',
            'costo_total' => 500,
            'otros_costos' => 500,
        ]);

        $summary = MaintenanceCostSummary::aggregate([$preventive, $corrective], true);

        self::assertSame(1500.0, $summary['cost']);
        self::assertSame(1000.0, $summary['preventive_cost']);
        self::assertSame(500.0, $summary['corrective_cost']);
        self::assertSame(0.0, $summary['other_origin_cost']);
    }

    public function testUnGrupoSinOtEsUnCeroReal(): void
    {
        $summary = MaintenanceCostSummary::aggregate([], true);

        self::assertSame(0.0, $summary['cost']);
        self::assertSame(0, $summary['orders']);
        self::assertFalse($summary['is_partial']);
        self::assertFalse($summary['all_without_amount']);
    }

    public function testConversionInconsistenteNoSeTomaComoCero(): void
    {
        $cost = $this->cost([
            'costo_total' => 100,
            'otros_costos' => 100,
            'moneda_original' => 'BRL',
            'importe_original' => 100,
            'importe_ars' => 0,
        ]);

        self::assertNull($cost->amountArs);
        self::assertTrue($cost->missingConversion);
        self::assertSame(WorkOrderMaintenanceCost::CALIDAD_CONVERSION_INCONSISTENTE, $cost->quality);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function row(array $overrides = []): array
    {
        return $overrides + [
            'id' => 1,
            'numero' => 'OT-1',
            'equipo_id' => 20,
            'equipo_label' => 'AA111AA',
            'sucursal_id' => 10,
            'fecha_finalizacion' => '2026-12-10 12:00:00',
            'origen' => 'PREVENTIVO',
            'costo_mano_obra' => 0,
            'costo_repuestos' => 0,
            'otros_costos' => 0,
            'costo_total' => 0,
            'moneda_original' => null,
            'importe_original' => null,
            'tipo_cambio_ars' => null,
            'fecha_tipo_cambio' => null,
            'origen_tipo_cambio' => null,
            'importe_ars' => null,
        ];
    }

    /** @param array<string,mixed> $overrides */
    private function cost(array $overrides = []): WorkOrderMaintenanceCost
    {
        return WorkOrderMaintenanceCost::fromRow($this->row($overrides));
    }
}
