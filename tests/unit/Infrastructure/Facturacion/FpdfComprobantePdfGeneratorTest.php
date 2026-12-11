<?php

declare(strict_types=1);

use App\Application\Facturacion\QrFiscal;
use App\Infrastructure\Facturacion\FpdfComprobantePdfGenerator;
use PHPUnit\Framework\TestCase;

/**
 * El PDF contiene el encabezado fiscal del emisor, el CAE y el QR embebido.
 * El texto se compara después de convertir de windows-1252 a UTF-8.
 */
final class FpdfComprobantePdfGeneratorTest extends TestCase
{
    public function testGeneraUnPdfConRazonSocialCaeYQr(): void
    {
        $pdf = (new FpdfComprobantePdfGenerator())->render($this->datos());

        self::assertStringStartsWith('%PDF', $pdf);
        self::assertGreaterThan(1000, strlen($pdf));

        $texto = iconv('windows-1252', 'UTF-8//IGNORE', $pdf);
        self::assertIsString($texto);
        self::assertStringContainsString('PAWLUK DUBLIN, MARIELA ELISA', $texto);
        self::assertStringContainsString('23280597864', $texto);
        self::assertStringContainsString('86501158195563', $texto);
        self::assertStringContainsString('Factura C', $texto);
        self::assertStringContainsString('HOMOLOGACIÓN', $texto);
    }

    public function testSinQrNoGeneraUnPdfIncompleto(): void
    {
        $datos = $this->datos();
        $datos['qr_url'] = '';

        $this->expectException(RuntimeException::class);

        (new FpdfComprobantePdfGenerator())->render($datos);
    }

    /** @return array<string,mixed> */
    private function datos(): array
    {
        return [
            'comprobante' => [
                'tipo_label' => 'Factura C',
                'punto_venta' => 1,
                'numero' => 104,
                'numero_visible' => '00000104',
                'fecha' => '2026-12-11',
                'moneda' => 'PES',
                'cotizacion' => '1.0000',
                'concepto_label' => 'Productos',
                'cae' => '86501158195563',
                'cae_vencimiento' => '2026-12-21',
                'cliente' => [
                    'nombre' => 'Acme S.A.',
                    'tipo_documento_label' => 'CUIT',
                    'documento' => '30712345678',
                    'condicion_iva_label' => 'Responsable Inscripto',
                ],
                'renglones' => [[
                    'secuencia' => 1,
                    'descripcion' => 'Servicio de transporte',
                    'cantidad' => '2.0000',
                    'precio_unitario' => '100.0000',
                    'alicuota_porcentaje' => '0.000',
                    'importe' => '200.00',
                ]],
                'imp_neto' => '200.00',
                'imp_iva' => '0.00',
                'imp_trib' => '0.00',
                'imp_tot_conc' => '0.00',
                'imp_op_ex' => '0.00',
                'imp_total' => '200.00',
                'observaciones' => null,
            ],
            'emisor' => [
                'cuit' => '23280597864',
                'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
                'nombre_fantasia' => 'TSA',
                'domicilio' => 'Concepción del Uruguay 2064',
                'localidad' => 'Oberá',
                'provincia' => 'Misiones',
                'codigo_postal' => '3360',
                'condicion_iva_id' => 1,
                'condicion_iva_label' => 'Responsable Inscripto',
                'ingresos_brutos' => '9146718849',
                'inicio_actividades' => '2009-07-01',
                'cuit_certificado' => '20233472035',
            ],
            'qr_url' => QrFiscal::url([
                'fecha' => '2026-12-11',
                'cuit' => '20233472035',
                'punto_venta' => 1,
                'tipo_comprobante' => 11,
                'numero' => 104,
                'importe' => '200.00',
                'moneda' => 'PES',
                'cotizacion' => '1.0000',
                'tipo_documento' => 80,
                'documento' => '30712345678',
                'cae' => '86501158195563',
            ]),
            'homologacion' => true,
            'faltantes' => [],
        ];
    }
}
