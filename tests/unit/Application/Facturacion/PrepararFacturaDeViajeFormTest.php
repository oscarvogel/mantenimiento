<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\PrepararFacturaDeViajeForm;
use App\Application\Facturacion\TramoFacturable;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryTramoFacturableReader;

/**
 * El prellenado de la factura de un viaje propone concepto 2 (servicios) y,
 * desde H4, el período de servicio con las fechas de fin de los tramos
 * elegidos: la más temprana como inicio y la más tardía como fin. Todo queda
 * editable antes de emitir.
 */
final class PrepararFacturaDeViajeFormTest extends TestCase
{
    public function testPrefillDeViajeProponeConceptoServiciosYElPeriodoDeLosTramos(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10'),
            $this->tramo(12, 2, '2026-12-08'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame(2, $prefill['concepto']);
        self::assertSame('2026-12-08', $prefill['fecha_servicio_desde'], 'Empieza el día de fin más temprano.');
        self::assertSame('2026-12-10', $prefill['fecha_servicio_hasta'], 'Termina el día de fin más tardío.');
        self::assertSame(date('Y-m-d'), $prefill['fecha']);
        self::assertSame($prefill['fecha'], $prefill['fecha_vencimiento_pago']);
    }

    public function testSinFechaDeFinUsaLaFechaDelComprobante(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar($this->tramo(11, 1, null));

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

        self::assertSame(date('Y-m-d'), $prefill['fecha_servicio_desde']);
        self::assertSame(date('Y-m-d'), $prefill['fecha_servicio_hasta']);
    }

    public function testTramosEnPesosPrellenanPesConSuEquivalenteEnPesos(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '1000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '500.5000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('1000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('500.5000', $prefill['renglones'][1]['precio_unitario']);
        self::assertSame('1500.50', $prefill['total_neto']);
    }

    public function testTramosEnDolaresConLaMismaCotizacionPrellenanDol(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '2500500.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '2500.5000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame('DOL', $prefill['moneda']);
        self::assertSame('1000.0000', $prefill['cotizacion']);
        self::assertSame('5000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('2500.5000', $prefill['renglones'][1]['precio_unitario']);
        self::assertSame('7500.50', $prefill['total_neto']);
    }

    public function testTramosEnEurosConLaMismaCotizacionPrellenanEur(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '1200500.0000', moneda: 'EUR', cotizacion: '1200.500000', fleteFacturacion: '1000.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

        self::assertSame('EUR', $prefill['moneda']);
        self::assertSame('1200.5000', $prefill['cotizacion']);
        self::assertSame('1000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('1000.00', $prefill['total_neto']);
    }

    public function testTramosEnDolaresConDistintaCotizacionFacturanEnPes(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '2750000.0000', moneda: 'USD', cotizacion: '1100.000000', fleteFacturacion: '2500.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('5000000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('2750000.0000', $prefill['renglones'][1]['precio_unitario']);
        self::assertSame('7750000.00', $prefill['total_neto']);
    }

    public function testMezclaDeMonedasFacturaEnPes(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '700.0000', moneda: 'ARS', cotizacion: '1.000000', fleteFacturacion: '700.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('5000000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('700.0000', $prefill['renglones'][1]['precio_unitario']);
        self::assertSame('5000700.00', $prefill['total_neto']);
    }

    public function testMonedaFueraDelCatalogoDeFacturacionFacturaEnPes(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'BRL', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('5000000.0000', $prefill['renglones'][0]['precio_unitario']);
        self::assertSame('5000000.00', $prefill['total_neto']);
    }

    public function testCotizacionCeroOInvalidaFacturaEnPes(): void
    {
        foreach (['0.000000', 'invalida', '1000.0000000'] as $cotizacion) {
            $tramos = new InMemoryTramoFacturableReader();
            $tramos->registrar(
                $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: $cotizacion, fleteFacturacion: '5000.0000'),
            );

            $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

            self::assertSame('PES', $prefill['moneda'], 'Cotización: ' . $cotizacion);
            self::assertSame('1.0000', $prefill['cotizacion']);
            self::assertSame('5000000.0000', $prefill['renglones'][0]['precio_unitario']);
        }
    }

    public function testFleteEnLaMonedaCeroFacturaEnPes(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '0.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

        self::assertSame('PES', $prefill['moneda']);
        self::assertSame('1.0000', $prefill['cotizacion']);
        self::assertSame('5000000.0000', $prefill['renglones'][0]['precio_unitario']);
    }

    public function testCotizacionesEquivalentesARedondearA4DecimalesCompartenCotizacion(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.123450', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '2500000.0000', moneda: 'USD', cotizacion: '1000.123451', fleteFacturacion: '2500.0000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame('DOL', $prefill['moneda']);
        self::assertSame('1000.1235', $prefill['cotizacion']);
        self::assertSame('7500.00', $prefill['total_neto']);
    }

    public function testNetosPorMonedaIncluyePesYLaMonedaExtranjeraCompartida(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '2500500.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '2500.5000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11, 12]);

        self::assertSame([
            'PES' => '7500500.00',
            'DOL' => '7500.50',
        ], $prefill['netos_por_moneda']);
    }

    public function testNetosPorMonedaIncluyeEurosCuandoTodosLosTramosEstanEnEuros(): void
    {
        $tramos = new InMemoryTramoFacturableReader();
        $tramos->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '1200500.0000', moneda: 'EUR', cotizacion: '1200.500000', fleteFacturacion: '1000.5000'),
        );

        $prefill = $this->caso($tramos)->execute($this->actor(), 1, [11]);

        self::assertSame([
            'PES' => '1200500.00',
            'EUR' => '1000.50',
        ], $prefill['netos_por_moneda']);
    }

    public function testNetosPorMonedaSoloIncluyePesSiSeMezclanMonedasOSiFaltaFleteExtranjero(): void
    {
        $mezcla = new InMemoryTramoFacturableReader();
        $mezcla->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '5000.0000'),
            $this->tramo(12, 2, '2026-12-09', fleteFacturacionArs: '700.0000', moneda: 'ARS', cotizacion: '1.000000', fleteFacturacion: '700.0000'),
        );

        self::assertSame(
            ['PES' => '5000700.00'],
            $this->caso($mezcla)->execute($this->actor(), 1, [11, 12])['netos_por_moneda'],
        );

        $sinFlete = new InMemoryTramoFacturableReader();
        $sinFlete->registrar(
            $this->tramo(11, 1, '2026-12-10', fleteFacturacionArs: '5000000.0000', moneda: 'USD', cotizacion: '1000.000000', fleteFacturacion: '0.0000'),
        );

        self::assertSame(
            ['PES' => '5000000.00'],
            $this->caso($sinFlete)->execute($this->actor(), 1, [11])['netos_por_moneda'],
        );
    }

    private function caso(InMemoryTramoFacturableReader $tramos): PrepararFacturaDeViajeForm
    {
        $readModel = new class implements ComprobanteReadModel {
            public function list(int $companyId, ComprobanteFilters $filters): array
            {
                return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 10, 'total' => 0, 'totalPages' => 1]];
            }

            public function find(int $companyId, int $comprobanteId): ?array
            {
                return null;
            }

            public function searchClientes(int $companyId, string $term, int $limit = 20): array
            {
                return [];
            }

            public function cliente(int $companyId, int $clienteId): ?array
            {
                return null;
            }

            public function alicuotas(int $companyId): array
            {
                return [
                    ['id' => 1, 'codigo_arca' => 3, 'nombre' => 'IVA 0%', 'porcentaje' => '0.000'],
                    ['id' => 2, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000'],
                ];
            }

            public function alicuota(int $companyId, int $alicuotaId): ?array
            {
                return null;
            }
        };

        return new PrepararFacturaDeViajeForm($tramos, $readModel);
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 7, false, true, ['Administrador'], ['facturacion.emitir', 'viajes.ver'], []);
    }

    private function tramo(
        int $id,
        int $orden,
        ?string $fechaFin,
        string $fleteFacturacionArs = '1000.0000',
        string $moneda = 'ARS',
        string $cotizacion = '1.000000',
        ?string $fleteFacturacion = null,
    ): TramoFacturable {
        return new TramoFacturable(
            tramoId: $id,
            viajeId: 1,
            viajeNumero: 9,
            viajeEstado: 'EN_CURSO',
            orden: $orden,
            origen: 'Oberá',
            destino: 'Posadas',
            fechaFin: $fechaFin,
            clienteId: 10,
            clienteNombre: 'Acme S.A.',
            documento: '30712345678',
            documentoTipo: 80,
            condicionIvaId: 1,
            fleteFacturacionArs: $fleteFacturacionArs,
            moneda: $moneda,
            cotizacion: $cotizacion,
            fleteFacturacion: $fleteFacturacion ?? $fleteFacturacionArs,
            puedeFacturar: true,
            motivoBloqueo: null,
        );
    }
}
