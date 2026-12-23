<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Facturacion;

use App\Domain\Facturacion\Exportacion;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

final class ExportacionTest extends TestCase
{
    public function testBienesNormalizaPermisoNyFechaDePago(): void
    {
        $exportacion = Exportacion::desde(
            tipoExpo: 1,
            dstCmp: 200,
            dstCmpNombre: ' Paraguay ',
            domicilioCliente: ' Avda. Mariscal López 1234 ',
            cuitPaisCliente: '800123456',
            idImpositivo: null,
            formaPago: ' 1 ',
            incoterms: ' FOB ',
            incotermsDs: ' Puerto ',
            idiomaCbte: 1,
            fechaPago: new DateTimeImmutable('2026-12-20'),
            permisoExistente: null,
            fechaComprobante: new DateTimeImmutable('2026-12-11'),
        );

        self::assertSame(1, $exportacion->tipoExpo());
        self::assertSame(200, $exportacion->dstCmp());
        self::assertSame('Paraguay', $exportacion->dstCmpNombre());
        self::assertSame('Avda. Mariscal López 1234', $exportacion->domicilioCliente());
        self::assertSame('800123456', $exportacion->cuitPaisCliente());
        self::assertNull($exportacion->idImpositivo());
        self::assertSame('1', $exportacion->formaPago());
        self::assertSame('FOB', $exportacion->incoterms());
        self::assertSame('Puerto', $exportacion->incotermsDs());
        self::assertSame(1, $exportacion->idiomaCbte());
        self::assertNull($exportacion->fechaPago(), 'Bienes no envía fecha de pago.');
        self::assertSame('N', $exportacion->permisoExistente());
    }

    public function testServiciosExigeFechaDePagoNoAnteriorYNormalizaPermiso(): void
    {
        $exportacion = Exportacion::desde(
            tipoExpo: 2,
            dstCmp: 200,
            dstCmpNombre: null,
            domicilioCliente: 'Asunción',
            cuitPaisCliente: null,
            idImpositivo: 'PY-800123456',
            formaPago: '2',
            incoterms: null,
            incotermsDs: null,
            idiomaCbte: 2,
            fechaPago: new DateTimeImmutable('2026-12-11'),
            permisoExistente: 'N',
            fechaComprobante: new DateTimeImmutable('2026-12-11'),
        );

        self::assertSame(2, $exportacion->tipoExpo());
        self::assertNull($exportacion->permisoExistente(), 'Servicios normaliza permiso a null.');
        self::assertSame('2026-12-11', $exportacion->fechaPago()?->format('Y-m-d'));
    }

    public function testRechazaTipoExpoInvalidoYPaisDestinoNoPositivo(): void
    {
        $this->assertRechaza(['tipoExpo' => 3], 'tipo de exportación');
        $this->assertRechaza(['dstCmp' => 0], 'país destino');
    }

    public function testExigeCuitPaisOIdImpositivoYValidaFormatos(): void
    {
        $this->assertRechaza([
            'cuitPaisCliente' => null,
            'idImpositivo' => null,
        ], 'CUIT del país');
        $this->assertRechaza(['cuitPaisCliente' => '80-123'], 'solo dígitos');
        $this->assertRechaza(['cuitPaisCliente' => '123456789012'], 'hasta 11');
        $this->assertRechaza(['idImpositivo' => str_repeat('a', 51)], 'hasta 50');
        $this->assertRechaza(['domicilioCliente' => '   '], 'domicilio');
        $this->assertRechaza(['formaPago' => ''], 'forma de pago');
    }

    public function testBienesExigeIncotermYMensajesHumanos(): void
    {
        $this->assertRechaza(['incoterms' => null], 'incoterm');
        $this->assertRechaza(['incoterms' => 'FOBX'], 'hasta 3');
        $this->assertRechaza(['incotermsDs' => str_repeat('a', 21)], 'hasta 20');
        $this->assertRechaza(['permisoExistente' => 'S'], 'solo puede ser "N"');
        $this->assertRechaza(['idiomaCbte' => 4], 'idioma');
    }

    public function testServiciosExigeFechaDePagoYNoAnteriorAlComprobante(): void
    {
        $this->assertRechaza([
            'tipoExpo' => 2,
            'incoterms' => null,
            'fechaPago' => null,
        ], 'fecha de pago');

        $this->assertRechaza([
            'tipoExpo' => 2,
            'incoterms' => null,
            'fechaPago' => new DateTimeImmutable('2026-12-10'),
        ], 'anterior a la fecha del comprobante');
    }

    /** @param array<string,mixed> $overrides */
    private function assertRechaza(array $overrides, string $mensaje): void
    {
        $valores = array_merge([
            'tipoExpo' => 1,
            'dstCmp' => 200,
            'dstCmpNombre' => 'Paraguay',
            'domicilioCliente' => 'Asunción',
            'cuitPaisCliente' => '800123456',
            'idImpositivo' => null,
            'formaPago' => '1',
            'incoterms' => 'FOB',
            'incotermsDs' => null,
            'idiomaCbte' => 1,
            'fechaPago' => null,
            'permisoExistente' => null,
            'fechaComprobante' => new DateTimeImmutable('2026-12-11'),
        ], $overrides);

        try {
            Exportacion::desde(...$valores);
            self::fail('Debía rechazar: ' . json_encode($overrides));
        } catch (DomainException $exception) {
            self::assertStringContainsString($mensaje, $exception->getMessage());
        }
    }
}
