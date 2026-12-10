<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteAsociado;
use App\Application\Facturacion\ComprobanteParaAutorizar;
use PHPUnit\Framework\TestCase;

/**
 * Contrato del DTO que se presenta ante ARCA: sin numero (lo asigna ARCA) y
 * sin un solo `float` (los importes son strings decimales validados).
 */
final class ComprobanteParaAutorizarTest extends TestCase
{
    public function testConstruccionValidaConDefaultsDeConsumidorFinal(): void
    {
        $comprobante = $this->comprobante();

        self::assertSame('PES', $comprobante->moneda);
        self::assertSame('1.00', $comprobante->cotizacion);
        self::assertSame(1, $comprobante->concepto);
        self::assertSame(99, $comprobante->docTipo, 'Consumidor final: doc_tipo 99.');
        self::assertSame('0', $comprobante->docNro, 'Consumidor final: doc_nro "0".');
        self::assertSame('1210.00', $comprobante->impTotal);
        self::assertSame([], $comprobante->comprobantesAsociados);
        self::assertSame(4, $comprobante->condicionIvaReceptorId);
    }

    public function testRechazaCondicionIvaReceptorIdCero(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->comprobante(['condicionIvaReceptorId' => 0]);
    }

    public function testNoTieneNumeroNiNingunFloat(): void
    {
        self::assertFalse(
            property_exists(ComprobanteParaAutorizar::class, 'numero'),
            'ARCA asigna el numero: el DTO no debe conocerlo antes de autorizar.',
        );

        $reflection = new ReflectionClass(ComprobanteParaAutorizar::class);

        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();
            self::assertNotSame(
                'float',
                $type instanceof ReflectionNamedType ? $type->getName() : null,
                'La propiedad ' . $property->getName() . ' no puede ser float: los importes son strings.',
            );
        }

        $source = file_get_contents(APPPATH . 'Application/Facturacion/ComprobanteParaAutorizar.php');
        self::assertIsString($source);
        self::assertDoesNotMatchRegularExpression(
            '/\bfloat\s+\$/',
            $source,
            'Ningun parametro ni propiedad puede declararse float.',
        );
    }

    /**
     * @dataProvider importesInvalidos
     */
    public function testRechazaImportesInvalidos(string $valor): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->comprobante(['impTotal' => $valor]);
    }

    /** @return iterable<string, array{0: string}> */
    public static function importesInvalidos(): iterable
    {
        yield 'tres decimales' => ['12.345'];
        yield 'texto' => ['abc'];
        yield 'negativo' => ['-1.00'];
        yield 'un decimal' => ['12.3'];
        yield 'sin decimales' => ['12'];
        yield 'vacio' => [''];
    }

    public function testRechazaImportesInvalidosEnAlicuotasYTributos(): void
    {
        try {
            $this->comprobante(['alicuotasIva' => [['id' => 5, 'baseImponible' => '1000.00', 'importe' => '105.000']]]);
            self::fail('Una alicuota con importe de tres decimales debe rechazarse.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('alicuota de IVA', $exception->getMessage());
        }

        try {
            $this->comprobante(['tributos' => [[
                'id' => 1, 'descripcion' => 'IIBB', 'baseImponible' => '1000.00',
                'alicuota' => '3.50', 'importe' => '-35.00',
            ]]]);
            self::fail('Un tributo con importe negativo debe rechazarse.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('tributo', $exception->getMessage());
        }
    }

    public function testRechazaReferenciaExternaVaciaYConceptoInvalido(): void
    {
        try {
            $this->comprobante(['externalReference' => '  ']);
            self::fail('Sin referencia externa no hay idempotencia posible.');
        } catch (InvalidArgumentException) {
            // Esperado.
        }

        $this->expectException(InvalidArgumentException::class);
        $this->comprobante(['concepto' => 4]);
    }

    public function testAceptaNotaDeCreditoConAsociadoYAlicuotasYTributosValidos(): void
    {
        $comprobante = $this->comprobante([
            'tipoComprobante' => 3,
            'alicuotasIva' => [['id' => 5, 'baseImponible' => '1000.00', 'importe' => '105.00']],
            'tributos' => [[
                'id' => 1, 'descripcion' => 'IIBB', 'baseImponible' => '1000.00',
                'alicuota' => '3.50', 'importe' => '35.00',
            ]],
            'comprobantesAsociados' => [
                new ComprobanteAsociado(6, 1, 123, '20123456786', new DateTimeImmutable('2026-12-01')),
            ],
        ]);

        self::assertCount(1, $comprobante->alicuotasIva);
        self::assertCount(1, $comprobante->tributos);
        self::assertSame(123, $comprobante->comprobantesAsociados[0]->numero);
    }

    /**
     * @param  array<string, mixed> $overrides
     */
    private function comprobante(array $overrides = []): ComprobanteParaAutorizar
    {
        $defaults = [
            'companyId' => 7,
            'tipoComprobante' => 6,
            'puntoVenta' => 1,
            'fecha' => new DateTimeImmutable('2026-12-10'),
            'externalReference' => 'facturacion-test-0001',
            'clienteNombre' => 'Cliente de prueba',
            'condicionIvaReceptorId' => 4,
            'impTotal' => '1210.00',
            'impNeto' => '1000.00',
        ];

        return new ComprobanteParaAutorizar(...array_merge($defaults, $overrides));
    }
}
