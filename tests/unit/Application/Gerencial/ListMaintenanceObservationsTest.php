<?php

declare(strict_types=1);

use App\Application\Gerencial\ListMaintenanceObservations;
use App\Application\Gerencial\MaintenanceObservationFilters;
use App\Application\Gerencial\Port\MaintenanceCostReadModel;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;

final class ListMaintenanceObservationsTest extends TestCase
{
    public function testSinMontoOpensTheRowAndKeepsTheOrderLink(): void
    {
        $payload = (new ListMaintenanceObservations($this->fake()))->execute(
            $this->actor(),
            new MaintenanceObservationFilters('2026-12-01', '2026-12-31', reason: 'sin_monto'),
        );

        self::assertSame(1, $payload['total']);
        self::assertSame('OT-1', $payload['items'][0]['number']);
        self::assertSame('Sin monto / revisar', $payload['items'][0]['reason_label']);
        self::assertNotNull($payload['items'][0]['url']);
        self::assertSame(1, $payload['counts']['missing_amount']);
        self::assertSame(1, $payload['counts']['missing_conversion']);
    }

    public function testForeignCurrencyWithoutConversionIsSeparateFromZero(): void
    {
        $payload = (new ListMaintenanceObservations($this->fake()))->execute(
            $this->actor(),
            new MaintenanceObservationFilters('2026-12-01', '2026-12-31', reason: 'sin_conversion'),
        );

        self::assertSame(1, $payload['total']);
        self::assertSame('OT-2', $payload['items'][0]['number']);
        self::assertSame('Moneda extranjera sin conversión histórica a ARS', $payload['items'][0]['reason_label']);
    }

    public function testPartsBreakdownObservationOnlyExistsWhenPartsAreExcluded(): void
    {
        $payload = (new ListMaintenanceObservations($this->fake()))->execute(
            $this->actor(),
            new MaintenanceObservationFilters('2026-12-01', '2026-12-31', reason: 'sin_desglose', includeParts: false),
        );

        self::assertSame(1, $payload['total']);
        self::assertSame('OT-3', $payload['items'][0]['number']);
    }

    public function testWithoutOrdersPermissionTheListDoesNotOfferTheOrderLink(): void
    {
        $payload = (new ListMaintenanceObservations($this->fake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.economico.ver'], [10]),
            new MaintenanceObservationFilters('2026-12-01', '2026-12-31', reason: 'sin_monto'),
        );

        self::assertNull($payload['items'][0]['url']);
        self::assertFalse($payload['can']['openOrders']);
    }

    public function testRequiresEconomicPermission(): void
    {
        $this->expectException(DomainException::class);

        (new ListMaintenanceObservations($this->fake()))->execute(
            new ActorContext(1, 5, false, false, [], ['viajes.ver'], [10]),
            new MaintenanceObservationFilters('2026-12-01', '2026-12-31'),
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.economico.ver', 'ordenes.ver'], [10]);
    }

    private function fake(): MaintenanceObservationCostFake
    {
        $fake = new MaintenanceObservationCostFake();
        $fake->rows = [
            $this->order(1, 'OT-1', 20, 'AA111AA', 0, 0, 0, 0),
            $this->order(2, 'OT-2', 20, 'AA111AA', 100, 0, 0, 100, [
                'moneda_original' => 'BRL', 'importe_original' => 100, 'importe_ars' => null,
            ]),
            $this->order(3, 'OT-3', 21, 'BB222BB', 1000, 0, 0, 0),
        ];

        return $fake;
    }

    /** @param array<string,mixed> $overrides */
    private function order(
        int $id,
        string $number,
        int $equipmentId,
        string $label,
        float $total,
        float $labor,
        float $parts,
        float $other,
        array $overrides = [],
    ): array {
        return $overrides + [
            'id' => $id,
            'numero' => $number,
            'equipo_id' => $equipmentId,
            'equipo_label' => $label,
            'sucursal_id' => 10,
            'fecha_finalizacion' => '2026-12-10 12:00:00',
            'origen' => 'CORRECTIVO',
            'costo_mano_obra' => $labor,
            'costo_repuestos' => $parts,
            'otros_costos' => $other,
            'costo_total' => $total,
            'moneda_original' => null,
            'importe_original' => null,
            'tipo_cambio_ars' => null,
            'fecha_tipo_cambio' => null,
            'origen_tipo_cambio' => null,
            'importe_ars' => null,
        ];
    }
}

final class MaintenanceObservationCostFake implements MaintenanceCostReadModel
{
    /** @var list<array<string,mixed>> */
    public array $rows = [];

    public function orders(
        int $companyId,
        ?array $branchIds,
        string $from,
        string $to,
        ?array $equipmentIds = null,
        ?int $branchId = null,
        ?int $equipmentId = null,
    ): array {
        return $this->rows;
    }
}
