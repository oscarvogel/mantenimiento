<?php

declare(strict_types=1);

use App\Application\Facturacion\QrFiscal;
use PHPUnit\Framework\TestCase;

/**
 * El QR fiscal tiene el payload oficial de ARCA: JSON en base64 dentro de la
 * URL, CUIT del certificado (no el legal), CAE y total del comprobante.
 */
final class QrFiscalTest extends TestCase
{
    public function testGeneraElPayloadOficialEnBase64(): void
    {
        $url = QrFiscal::url([
            'fecha' => '2026-12-11',
            'cuit' => '20233472035',
            'punto_venta' => 1,
            'tipo_comprobante' => 11,
            'numero' => 104,
            'importe' => '200.00',
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'tipo_documento' => 80,
            'documento' => '30-71234567-8',
            'cae' => '86501158195563',
        ]);

        $esperado = '{"ver":1,"fecha":"2026-12-11","cuit":20233472035,"ptoVta":1,"tipoCmp":11,"nroCmp":104,"importe":200,"moneda":"PES","ctz":1,"tipoDocRec":80,"nroDocRec":30712345678,"tipoCodAut":"E","codAut":86501158195563}';

        self::assertSame(QrFiscal::BASE_URL . urlencode(base64_encode($esperado)), $url);

        $payload = urldecode(substr($url, strlen(QrFiscal::BASE_URL)));
        self::assertSame($esperado, base64_decode($payload, true));
    }

    public function testUsaElCuitDelCertificadoYNoElLegal(): void
    {
        $url = QrFiscal::url([
            'fecha' => '2026-12-11',
            'cuit' => '20233472035',
            'punto_venta' => 4,
            'tipo_comprobante' => 11,
            'numero' => 104,
            'importe' => '121.00',
            'moneda' => 'PES',
            'cotizacion' => '1',
            'tipo_documento' => 80,
            'documento' => '23280597864',
            'cae' => '86501158195563',
        ]);

        $json = base64_decode(urldecode(substr($url, strlen(QrFiscal::BASE_URL))), true);
        $datos = json_decode((string) $json, true);

        self::assertSame(20233472035, $datos['cuit']);
        self::assertSame(86501158195563, $datos['codAut']);
        self::assertSame(121, $datos['importe']);
        self::assertSame('E', $datos['tipoCodAut']);
    }

    public function testRechazaUnaFichaSinCae(): void
    {
        $this->expectException(DomainException::class);

        QrFiscal::url([
            'fecha' => '2026-12-11',
            'cuit' => '20233472035',
            'punto_venta' => 1,
            'tipo_comprobante' => 11,
            'numero' => 104,
            'importe' => '200.00',
            'moneda' => 'PES',
            'cotizacion' => '1',
            'tipo_documento' => 80,
            'documento' => '30712345678',
        ]);
    }
}
