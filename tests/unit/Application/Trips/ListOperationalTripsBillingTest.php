<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Trips;

use App\Application\Facturacion\EstadoTramoFacturado;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use App\Application\Trips\EstadoFacturacionDeViajeResumen;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\ListOperationalTrips;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEstadoFacturacionDeViaje;
use Tests\Support\Facturacion\InMemoryTramoFacturableReader;

final class ListOperationalTripsBillingTest extends TestCase
{
    public function testTheTripStateFollowsTheFacturabilityOfItsLegs(): void
    {
        $lector = new InMemoryTramoFacturableReader();
        // Viaje 1: tramo abierto -> no facturable.
        $lector->registrar($this->tramo(101, viajeId: 1, orden: 1, facturable: false, motivo: 'El tramo no está cerrado.'));
        // Viaje 2: sin datos fiscales -> no facturable.
        $lector->registrar($this->tramo(201, viajeId: 2, orden: 1, facturable: false, motivo: 'El cliente no tiene datos fiscales.'));
        // Viaje 3: flete en cero -> no facturable.
        $lector->registrar($this->tramo(301, viajeId: 3, orden: 1, facturable: false, motivo: 'El tramo no tiene flete de facturación en pesos.', flete: '0.0000'));
        // Viaje 4: facturable sin vínculo -> sin facturar.
        $lector->registrar($this->tramo(401, viajeId: 4, orden: 1));
        // Viaje 5: un tramo autorizado y otro pendiente de facturar -> parcial.
        $lector->registrar($this->tramo(501, viajeId: 5, orden: 1), $this->tramo(502, viajeId: 5, orden: 2));
        // Viaje 6: todos autorizados -> facturado.
        $lector->registrar($this->tramo(601, viajeId: 6, orden: 1), $this->tramo(602, viajeId: 6, orden: 2));
        // Viaje 7: emisión pendiente sin autorizados -> en proceso.
        $lector->registrar($this->tramo(701, viajeId: 7, orden: 1));
        // Viaje 8: cancelado con un tramo facturable -> no facturable.
        $lector->registrar($this->tramo(801, viajeId: 8, orden: 1, viajeEstado: 'CANCELADO'));

        $estados = new InMemoryEstadoFacturacionDeViaje();
        $estados->registrarTramo(new EstadoTramoFacturado(501, 100, 42, '00000042', 'AUTORIZADO', '74123456789012'));
        $estados->registrarTramo(new EstadoTramoFacturado(601, 101, 43, '00000043', 'AUTORIZADO', '74123456789013'));
        $estados->registrarTramo(new EstadoTramoFacturado(602, 101, 43, '00000043', 'AUTORIZADO', '74123456789013'));
        $estados->registrarTramo(new EstadoTramoFacturado(701, 102, null, null, 'PENDIENTE', null));

        $items = [
            $this->item(1, 'EN_CURSO', 1),
            $this->item(2, 'EN_CURSO', 1),
            $this->item(3, 'FINALIZADO', 1),
            $this->item(4, 'FINALIZADO', 1),
            $this->item(5, 'FINALIZADO', 2),
            $this->item(6, 'FINALIZADO', 2),
            $this->item(7, 'FINALIZADO', 1),
            $this->item(8, 'CANCELADO', 1),
        ];
        $details = [];
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $details[$id] = $this->detail($id, (string) $item['estado'], array_map(
                static fn (int $orden): array => ['id' => $id * 100 + $orden, 'orden' => $orden],
                range(1, (int) $item['tramos']),
            ));
        }
        $useCase = new GetOperationalTrip(new ListTripsBillingReadModel($items, $details), null, null, $lector, $estados);

        $porViaje = [];
        foreach (array_keys($details) as $id) {
            $porViaje[$id] = $useCase->execute($this->actor(), $id)['facturacion']['estado'];
        }
        self::assertSame(EstadoFacturacionDeViajeResumen::NO_FACTURABLE, $porViaje[1]);
        self::assertSame(EstadoFacturacionDeViajeResumen::NO_FACTURABLE, $porViaje[2]);
        self::assertSame(EstadoFacturacionDeViajeResumen::NO_FACTURABLE, $porViaje[3]);
        self::assertSame(EstadoFacturacionDeViajeResumen::SIN_FACTURAR, $porViaje[4]);
        self::assertSame(EstadoFacturacionDeViajeResumen::PARCIAL, $porViaje[5]);
        self::assertSame(EstadoFacturacionDeViajeResumen::FACTURADO, $porViaje[6]);
        self::assertSame(EstadoFacturacionDeViajeResumen::EN_PROCESO, $porViaje[7]);
        self::assertSame(EstadoFacturacionDeViajeResumen::NO_FACTURABLE, $porViaje[8]);
    }

    public function testTheListCarriesNoCustomerBillingForAnyone(): void
    {
        foreach ([['viajes.ver'], ['viajes.ver', 'viajes.operar', 'viajes.economico.ver', 'facturacion.emitir']] as $permissions) {
            $readModel = new ListTripsBillingReadModel([$this->item(1, 'FINALIZADO', 1)], []);
            $list = (new ListOperationalTrips($readModel))->execute(
                new ActorContext(1, 5, false, false, [], $permissions, [10, 20]),
                OperationalTripFilters::fromQuery([]),
            );

            self::assertSame([5, [10, 20]], $readModel->listQuery);
            self::assertCount(1, $list['trips']);
            self::assertStringNotContainsString('facturacion', json_encode($list, JSON_THROW_ON_ERROR));
        }
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.operar'], [10]);
    }

    /** @return array<string,mixed> */
    private function item(int $id, string $estado, int $tramos): array
    {
        return [
            'id' => $id,
            'numero' => 40 + $id,
            'estado' => $estado,
            'estado_label' => ucfirst(strtolower($estado)),
            'tramos' => $tramos,
            'tramos_cerrados' => $tramos,
        ];
    }

    private function tramo(
        int $id,
        int $viajeId,
        int $orden,
        bool $facturable = true,
        ?string $motivo = null,
        string $flete = '1000.0000',
        string $viajeEstado = 'FINALIZADO',
    ): TramoFacturable {
        return new TramoFacturable(
            tramoId: $id,
            viajeId: $viajeId,
            viajeNumero: 40 + $viajeId,
            viajeEstado: $viajeEstado,
            orden: $orden,
            origen: 'Oberá',
            destino: 'Posadas',
            fechaFin: $facturable ? '2026-12-10' : null,
            clienteId: $facturable ? 10 : null,
            clienteNombre: $facturable ? 'Acme S.A.' : null,
            documento: $facturable ? '30712345678' : null,
            documentoTipo: $facturable ? 80 : null,
            condicionIvaId: $facturable ? 1 : null,
            fleteFacturacionArs: $flete,
            moneda: 'ARS',
            cotizacion: '1.000000',
            fleteFacturacion: $flete,
            puedeFacturar: $facturable,
            motivoBloqueo: $motivo,
        );
    }

    /**
     * @param list<array{id:int,orden:int}> $legs
     * @return array<string,mixed>
     */
    private function detail(int $id, string $estado, array $legs): array
    {
        return [
            'company' => ['name' => 'TSA'],
            'trip' => [
                'id' => $id, 'numero' => 40 + $id, 'estado' => $estado, 'estado_label' => $estado,
                'sucursal_id' => 10, 'sucursal' => 'Oberá', 'km_salida' => 1000, 'km_regreso' => null,
            ],
            'assignments' => [],
            'legs' => array_map(static fn (array $leg): array => [
                'id' => $leg['id'],
                'orden' => $leg['orden'],
                'origen' => 'Oberá',
                'destino' => 'Posadas',
                'fecha_inicio' => '2026-12-09',
                'fecha_fin' => '2026-12-10',
                'flete_facturacion_ars' => 1000.0,
                'flete_liquidacion_ars' => 800.0,
            ], $legs),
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

final class ListTripsBillingReadModel implements OperationalTripReadModel
{
    public array $listQuery = [];

    /**
     * @param list<array<string,mixed>> $items
     * @param array<int,array<string,mixed>> $details
     */
    public function __construct(
        private readonly array $items,
        private readonly array $details,
    ) {
    }

    public function branches(int $companyId, ?array $branchIds): array { return []; }
    public function equipmentOptions(int $companyId, ?array $branchIds): array { return []; }
    public function driverOptions(int $companyId, ?array $branchIds): array { return []; }

    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array
    {
        $this->listQuery = [$companyId, $branchIds];

        return ['items' => $this->items, 'total' => count($this->items)];
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        return $this->details[$tripId] ?? null;
    }
}
