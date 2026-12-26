<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Trips;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use App\Application\Trips\EstadoFacturacionDeViajeResumen;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\GetTripCompanyResult;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;
use Tests\Support\Facturacion\InMemoryTramoFacturableReader;

final class TripBillingEnrichmentTest extends TestCase
{
    public function testGetOperationalTripEnrichesEachLegAndTheTripState(): void
    {
        $lector = new InMemoryTramoFacturableReader();
        $lector->registrar($this->tramo(11, orden: 1));
        $lector->registrar($this->tramo(12, orden: 2, facturable: false, motivo: 'El tramo no está cerrado.'));

        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(11, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));

        $caso = new GetOperationalTrip(
            new TripBillingFakeReadModel($this->detalle()),
            null,
            null,
            $lector,
            $estados,
        );

        $detalle = $caso->execute($this->actor(), 1);

        self::assertSame(EstadoFacturacionDeViajeResumen::PARCIAL, $detalle['facturacion']['estado']);
        self::assertSame('Parcial', $detalle['facturacion']['estado_label']);
        self::assertTrue($detalle['facturacion']['puede_emitir']);
        self::assertTrue($detalle['legs'][0]['puede_facturar']);
        self::assertSame(100, $detalle['legs'][0]['facturacion']['comprobante_id']);
        self::assertSame('00000042', $detalle['legs'][0]['facturacion']['numero_visible']);
        self::assertFalse($detalle['legs'][1]['puede_facturar']);
        self::assertSame('El tramo no está cerrado.', $detalle['legs'][1]['motivo_bloqueo']);
        self::assertArrayHasKey('billingCreate', $detalle['links']);
    }

    public function testGetOperationalTripWithoutBillingPortsKeepsTheOldShape(): void
    {
        $detalle = (new GetOperationalTrip(new TripBillingFakeReadModel($this->detalle())))
            ->execute($this->actor(), 1);

        self::assertArrayNotHasKey('facturacion', $detalle);
        self::assertArrayNotHasKey('facturacion', $detalle['legs'][0]);
    }

    public function testTheCompanyResultCarriesTheStateAndWhatIsNeededToInvoice(): void
    {
        $lector = new InMemoryTramoFacturableReader();
        $lector->registrar($this->tramo(11, orden: 1));
        $caso = new GetTripCompanyResult(new GetOperationalTrip(
            new TripBillingFakeReadModel($this->detalle()), null, null, $lector, new InMemoryEstadoFacturacionDeViaje(),
        ));
        $ver = static fn (string ...$extra): array => $caso->execute(
            new ActorContext(1, 7, false, true, [], ['viajes.ver', 'viajes.economico.ver', ...$extra], []),
            1,
        );

        $admin = $ver('facturacion.emitir', 'facturacion.ver');
        self::assertSame('Sin facturar', $admin['facturacion']['estado_label']);
        self::assertTrue($admin['facturacion']['puede_emitir']);
        self::assertTrue($admin['legs'][0]['puede_facturar']);
        self::assertSame(base_url('mantenimiento/facturacion/emitir'), $admin['links']['billingCreate']);
        self::assertSame(base_url('mantenimiento/facturacion/'), $admin['links']['billingBase']);

        $gerencial = $ver();
        self::assertFalse($gerencial['facturacion']['puede_emitir']);
        self::assertNull($gerencial['links']['billingBase']);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 7, false, true, ['Administrador'], ['viajes.ver', 'facturacion.emitir'], []);
    }

    private function tramo(int $id, int $orden, bool $facturable = true, ?string $motivo = null): TramoFacturable
    {
        return new TramoFacturable(
            tramoId: $id,
            viajeId: 1,
            viajeNumero: 9,
            viajeEstado: 'EN_CURSO',
            orden: $orden,
            origen: 'Oberá',
            destino: 'Posadas',
            fechaFin: $facturable ? '2026-12-10' : null,
            clienteId: 10,
            clienteNombre: 'Acme S.A.',
            documento: '30712345678',
            documentoTipo: 80,
            condicionIvaId: 1,
            fleteFacturacionArs: '1000.0000',
            moneda: 'ARS',
            cotizacion: '1.000000',
            fleteFacturacion: '1000.0000',
            puedeFacturar: $facturable,
            motivoBloqueo: $motivo,
        );
    }

    /** @return array<string,mixed> */
    private function detalle(): array
    {
        return [
            'company' => ['name' => 'TSA'],
            'trip' => [
                'id' => 1, 'numero' => 9, 'estado' => 'EN_CURSO', 'estado_label' => 'En curso',
                'sucursal_id' => 1, 'sucursal' => 'Oberá', 'km_salida' => 1000, 'km_regreso' => null,
            ],
            'assignments' => [],
            'legs' => [
                ['id' => 11, 'orden' => 1, 'origen' => 'Oberá', 'destino' => 'Posadas', 'fecha_inicio' => '2026-12-09', 'fecha_fin' => '2026-12-10', 'flete_facturacion_ars' => 1000.0, 'flete_liquidacion_ars' => 800.0],
                ['id' => 12, 'orden' => 2, 'origen' => 'Posadas', 'destino' => 'Encarnación', 'fecha_inicio' => null, 'fecha_fin' => null, 'flete_facturacion_ars' => 500.0, 'flete_liquidacion_ars' => 400.0],
            ],
            'cancelled_legs' => [],
            'stops' => [],
            'fuel' => [],
            'expenses' => [],
            'cashMovements' => [],
            'otherEarnings' => [],
            'logbook' => [],
            'settlement_payment' => null,
            'options' => [],
        ];
    }
}

final class TripBillingFakeReadModel implements OperationalTripReadModel
{
    /** @param array<string,mixed>|null $detail @param list<array<string,mixed>> $items */
    public function __construct(
        private readonly ?array $detail,
        private readonly array $items = [],
    ) {
    }

    public function branches(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function equipmentOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function driverOptions(int $companyId, ?array $branchIds): array
    {
        return [];
    }

    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array
    {
        return ['items' => $this->items, 'total' => count($this->items)];
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        return $this->detail;
    }
}
