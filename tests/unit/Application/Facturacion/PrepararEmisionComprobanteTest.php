<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteEmisionInput;
use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\ComprobanteLineaInput;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Facturacion\PrepararEmisionComprobante;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;

/**
 * El preparador resuelve la alícuota contra el catálogo de la empresa y
 * valida los datos de la pantalla antes de crear el borrador. El porcentaje
 * nunca llega del navegador.
 */
final class PrepararEmisionComprobanteTest extends TestCase
{
    public function testNormalizaComaDecimalYFormatoDeMilesALosStringsCanonicosDelDominio(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '250,00', '1.234,56', 2),
        ], tipo: 6, moneda: 'DOL', cotizacion: '1.234,56'));

        self::assertSame('250.0000', $command->renglones[0]->cantidad);
        self::assertSame('1234.5600', $command->renglones[0]->precioUnitario);
        self::assertSame('1234.5600', $command->cotizacion);
    }

    public function testAceptaPuntoDecimalYNoCambiaElValor(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1.5', '250.00', 2),
        ], tipo: 6));

        self::assertSame('1.5000', $command->renglones[0]->cantidad);
        self::assertSame('250.0000', $command->renglones[0]->precioUnitario);
    }

    public function testRechazaDecimalesInvalidosConMensajePorRenglon(): void
    {
        foreach (['-1', '', 'abc', '1.23456', '1,234,56'] as $invalid) {
            try {
                $this->preparer()->execute($this->actor(), $this->input([
                    new ComprobanteLineaInput('Servicio', $invalid, '100', 2),
                ]));
                self::fail('Debe rechazar cantidad inválida: ' . $invalid);
            } catch (DomainException $exception) {
                self::assertMatchesRegularExpression('/renglón 1/i', $exception->getMessage());
            }
        }
    }

    public function testRechazaCotizacionInvalidaOVaciaEnMonedaExtranjera(): void
    {
        foreach (['-1', '0', '1,23456', ''] as $invalid) {
            try {
                $this->preparer()->execute($this->actor(), $this->input([
                    new ComprobanteLineaInput('Servicio', '1', '100', 2),
                ], tipo: 6, moneda: 'DOL', cotizacion: $invalid));
                self::fail('Debe rechazar cotización inválida: ' . $invalid);
            } catch (DomainException $exception) {
                self::assertStringContainsString('cotización', $exception->getMessage());
            }
        }
    }

    public function testTomaElPorcentajeDelCatalogoDeLaEmpresa(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '2', '100', 2),
        ], tipo: 6));

        self::assertCount(1, $command->renglones);
        self::assertSame(2, $command->renglones[0]->alicuotaIvaId);
        self::assertSame('21.000', $command->renglones[0]->alicuotaIvaPorcentaje);
        self::assertSame(5, $command->renglones[0]->alicuotaIvaCodigoArca, 'El código de ARCA se toma del catálogo de la empresa.');
        self::assertSame('PES', $command->moneda);
        self::assertSame('1.0000', $command->cotizacion);
    }

    public function testRechazaIvaEnUnaFacturaC(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('clase C');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 2),
        ]));
    }

    public function testAceptaFacturaCConAlicuotaCero(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 1),
        ]));

        self::assertSame(11, $command->tipoComprobante);
        self::assertSame('0.000', $command->renglones[0]->alicuotaIvaPorcentaje);
    }

    public function testRechazaUnaAlicuotaDeOtraEmpresaAntesDeEmitir(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no está disponible para la empresa');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 99),
        ]));
    }

    public function testRechazaCantidadesNegativas(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Renglón 1');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '-1', '100', 2),
        ]));
    }

    public function testRechazaRenglonesVaciosYDescripcionesVacias(): void
    {
        try {
            $this->preparer()->execute($this->actor(), $this->input([]));
            self::fail('Un comprobante sin renglones no debe prepararse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('al menos un renglón', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('necesita una descripción');
        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('   ', '1', '100', 2),
        ]));
    }

    public function testRechazaUnTipoQueLaPantallaNoOfrece(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Factura A, B o C');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 2),
        ], tipo: 3));
    }

    public function testUnSuperadministradorSinEmpresaNoEmite(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso');

        $this->preparer()->execute(
            new ActorContext(1, null, true, false, [], ['facturacion.emitir'], []),
            $this->input([new ComprobanteLineaInput('Servicio', '1', '100', 2)]),
        );
    }

    public function testLosFiltrosDescartanValoresInvalidos(): void
    {
        $filters = new ComprobanteFilters(
            search: '  Acme  ',
            tipo: 999,
            estado: 'rechazado',
            from: '2026-12-01',
            to: 'no-es-fecha',
            page: 0,
            perPage: 1000,
        );

        self::assertSame('Acme', $filters->search);
        self::assertNull($filters->tipo);
        self::assertSame('RECHAZADO', $filters->estado);
        self::assertSame('2026-12-01', $filters->from);
        self::assertNull($filters->to);
        self::assertSame(1, $filters->page);
        self::assertSame(100, $filters->perPage);
    }

    public function testUnComprobanteDeServiciosExigeElPeriodoYElVencimiento(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('desde cuándo');

        $this->preparer()->execute($this->actor(), $this->input(
            [new ComprobanteLineaInput('Servicio', '1', '100', 2)],
            tipo: 6,
            concepto: 2,
        ));
    }

    public function testElPeriodoNoPuedeTerminarAntesDeEmpezar(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no puede ser posterior');

        $this->preparer()->execute($this->actor(), $this->input(
            [new ComprobanteLineaInput('Servicio', '1', '100', 2)],
            tipo: 6,
            concepto: 2,
            desde: new DateTimeImmutable('2026-12-31'),
            hasta: new DateTimeImmutable('2026-12-01'),
            vencimiento: new DateTimeImmutable('2026-12-11'),
        ));
    }

    public function testElVencimientoNoPuedeSerAnteriorALaFechaDelComprobante(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('anterior a la fecha del comprobante');

        $this->preparer()->execute($this->actor(), $this->input(
            [new ComprobanteLineaInput('Servicio', '1', '100', 2)],
            tipo: 6,
            concepto: 2,
            desde: new DateTimeImmutable('2026-11-01'),
            hasta: new DateTimeImmutable('2026-11-30'),
            vencimiento: new DateTimeImmutable('2026-12-01'),
        ));
    }

    public function testUnServicioValidoLlevaLasTresFechasAlComando(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input(
            [new ComprobanteLineaInput('Servicio', '1', '100', 2)],
            tipo: 6,
            concepto: 2,
            desde: new DateTimeImmutable('2026-11-01'),
            hasta: new DateTimeImmutable('2026-11-30'),
            vencimiento: new DateTimeImmutable('2026-12-11'),
        ));

        self::assertSame(2, $command->concepto);
        self::assertSame('2026-11-01', $command->fechaServicioDesde?->format('Y-m-d'));
        self::assertSame('2026-11-30', $command->fechaServicioHasta?->format('Y-m-d'));
        self::assertSame('2026-12-11', $command->fechaVencimientoPago?->format('Y-m-d'));
    }

    public function testUnComprobanteDeProductosDescartaLasFechasDeServicio(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input(
            [new ComprobanteLineaInput('Producto', '1', '100', 2)],
            tipo: 6,
            concepto: 1,
            desde: new DateTimeImmutable('2026-11-01'),
            hasta: new DateTimeImmutable('2026-11-30'),
            vencimiento: new DateTimeImmutable('2026-12-11'),
        ));

        self::assertNull($command->fechaServicioDesde);
        self::assertNull($command->fechaServicioHasta);
        self::assertNull($command->fechaVencimientoPago);
    }

    public function testSaneaLaDescripcionHtmlYLasObservaciones(): void
    {
        $command = $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('<strong>Servicio</strong><br><em>detalle</em>', '1', '100', 2),
        ], tipo: 6, observaciones: '<script>alert(1)</script><u>Conforme</u>'));

        self::assertSame('<strong>Servicio</strong><br><em>detalle</em>', $command->renglones[0]->descripcion);
        self::assertSame('<u>Conforme</u>', $command->observaciones);
    }

    public function testRechazaDescripcionSoloConFormatoVacio(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El renglón 1 necesita una descripción.');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('<br><strong> </strong>', '1', '100', 2),
        ], tipo: 6));
    }

    public function testRechazaDescripcionYObservacionesDeMasDe5000CaracteresVisibles(): void
    {
        try {
            $this->preparer()->execute($this->actor(), $this->input([
                new ComprobanteLineaInput(str_repeat('a', 5001), '1', '100', 2),
            ], tipo: 6));
            self::fail('La descripción de más de 5000 caracteres debe rechazarse.');
        } catch (DomainException $exception) {
            self::assertSame('La descripción del renglón 1 admite hasta 5000 caracteres.', $exception->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Las observaciones admiten hasta 5000 caracteres.');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 2),
        ], tipo: 6, observaciones: str_repeat('a', 5001)));
    }

    public function testRechazaCotizacion10000EnMonedaExtranjera(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no puede quedar en 1,0000 para moneda extranjera');

        $this->preparer()->execute($this->actor(), $this->input([
            new ComprobanteLineaInput('Servicio', '1', '100', 2),
        ], tipo: 6, moneda: 'EUR', cotizacion: '1'));
    }

    private function preparer(): PrepararEmisionComprobante
    {
        return new PrepararEmisionComprobante(new FacturacionReadModelStub());
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 1, false, true, [], ['facturacion.emitir'], []);
    }

    /** @param list<ComprobanteLineaInput> $lineas */
    private function input(
        array $lineas,
        int $tipo = 11,
        int $concepto = 1,
        ?DateTimeImmutable $desde = null,
        ?DateTimeImmutable $hasta = null,
        ?DateTimeImmutable $vencimiento = null,
        string $moneda = 'PES',
        string $cotizacion = '1.0000',
        ?string $observaciones = null,
    ): ComprobanteEmisionInput {
        return new ComprobanteEmisionInput(
            clienteId: 10,
            tipoComprobante: $tipo,
            puntoVenta: 1,
            fecha: new DateTimeImmutable('2026-12-11'),
            referenciaExterna: 'fact-prueba',
            renglones: $lineas,
            concepto: $concepto,
            moneda: $moneda,
            cotizacion: $cotizacion,
            fechaServicioDesde: $desde,
            fechaServicioHasta: $hasta,
            fechaVencimientoPago: $vencimiento,
            observaciones: $observaciones,
        );
    }
}

final class FacturacionReadModelStub implements ComprobanteReadModel
{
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
        foreach ($this->alicuotas($companyId) as $alicuota) {
            if ($alicuota['id'] === $alicuotaId) {
                return $alicuota;
            }
        }

        return null;
    }
}
