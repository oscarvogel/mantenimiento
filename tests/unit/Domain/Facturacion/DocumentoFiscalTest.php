<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Facturacion;

use App\Domain\Facturacion\DocumentoFiscal;
use DomainException;
use PHPUnit\Framework\TestCase;

final class DocumentoFiscalTest extends TestCase
{
    public function testAceptaUnCuitConGuionesYLoNormalizaADigitos(): void
    {
        $documento = DocumentoFiscal::desde(DocumentoFiscal::CUIT, '20-12345678-9');

        self::assertSame(DocumentoFiscal::CUIT, $documento->tipo());
        self::assertSame('20123456789', $documento->numero());
    }

    public function testAceptaUnCuitConPuntosYEspacios(): void
    {
        $documento = DocumentoFiscal::desde(DocumentoFiscal::CUIT, ' 20.123.45678-9 ');

        self::assertSame('20123456789', $documento->numero());
    }

    public function testRechazaUnCuitDeDiezDigitos(): void
    {
        $this->expectException(DomainException::class);

        DocumentoFiscal::desde(DocumentoFiscal::CUIT, '2012345678');
    }

    public function testAceptaUnDniDeSieteUOchoDigitos(): void
    {
        self::assertSame('1234567', DocumentoFiscal::desde(DocumentoFiscal::DNI, '1234567')->numero());
        self::assertSame('12345678', DocumentoFiscal::desde(DocumentoFiscal::DNI, '12.345.678')->numero());
    }

    public function testRechazaUnDniDeSeisDigitos(): void
    {
        $this->expectException(DomainException::class);

        DocumentoFiscal::desde(DocumentoFiscal::DNI, '123456');
    }

    public function testRechazaUnClienteSinTipoDeDocumento(): void
    {
        $this->expectException(DomainException::class);

        DocumentoFiscal::desde(null, '20123456789');
    }

    public function testRechazaUnClienteSinNumeroDeDocumento(): void
    {
        $this->expectException(DomainException::class);

        DocumentoFiscal::desde(DocumentoFiscal::CUIT, '   ');
    }

    public function testRechazaUnDocumentoConLetras(): void
    {
        $this->expectException(DomainException::class);

        DocumentoFiscal::desde(DocumentoFiscal::CUIT, '20A123456789');
    }
}
