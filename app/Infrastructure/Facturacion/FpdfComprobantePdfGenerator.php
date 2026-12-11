<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\ComprobantePdfRenderer;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use FPDF;
use RuntimeException;

/**
 * Comprobante de venta autorizado en PDF, con el QR fiscal de ARCA.
 *
 * Es un documento fiscal: el encabezado muestra el CUIT legal del emisor y el
 * QR lleva el CUIT del certificado con el que el portal firmó. Si ambos
 * difieren, el PDF se marca como HOMOLOGACIÓN para que no se confunda con un
 * comprobante de producción. El texto se codifica a windows-1252 como el resto
 * de los PDF del sistema; el QR viaja como PNG embebido y su archivo temporal
 * se borra siempre.
 */
final class FpdfComprobantePdfGenerator implements ComprobantePdfRenderer
{
    public function render(array $comprobante): string
    {
        $header = $comprobante['comprobante'] ?? [];
        $emisor = $comprobante['emisor'] ?? [];
        $cliente = $header['cliente'] ?? [];
        $renglones = $header['renglones'] ?? [];
        $faltantes = $comprobante['faltantes'] ?? [];

        $pdf = new class ('P', 'mm', 'A4') extends FPDF {
            public function Footer(): void
            {
                $this->SetY(-11);
                $this->SetFont('Arial', '', 7);
                $this->SetTextColor(110, 120, 130);
                $this->Cell(0, 4, $this->encode('Comprobante de venta - Página ' . $this->PageNo()), 0, 0, 'R');
            }

            public function encode(string $value): string
            {
                $converted = iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $value);

                return $converted === false ? $value : $converted;
            }
        };

        $pdf->SetTitle($pdf->encode('Comprobante ' . (string) ($header['tipo_label'] ?? '') . ' ' . (string) ($header['numero_visible'] ?? '')));
        $pdf->SetAuthor('Mantenimiento');
        // Sin compresión el texto queda legible en el archivo: el PDF se
        // archiva y se audita, y un test puede verificar su contenido.
        $pdf->SetCompression(false);
        $pdf->SetMargins(12, 11, 12);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->AddPage();

        $this->encabezado($pdf, $emisor, $header);

        if (($comprobante['homologacion'] ?? false) === true) {
            $pdf->SetFillColor(255, 237, 213);
            $pdf->SetTextColor(154, 52, 18);
            $pdf->SetFont('Arial', 'B', 11);
            $pdf->Cell(0, 9, $pdf->encode('HOMOLOGACIÓN - Comprobante de prueba'), 1, 1, 'C', true);
            $pdf->SetFont('Arial', '', 8);
            $pdf->Cell(0, 5, $pdf->encode('El CUIT del certificado no coincide con el CUIT legal del emisor. No válido como comprobante de producción.'), 0, 1, 'L');
            $pdf->SetTextColor(30, 30, 30);
            $pdf->Ln(1);
        }

        if ($faltantes !== []) {
            $pdf->SetFillColor(255, 248, 220);
            $pdf->SetTextColor(133, 77, 14);
            $pdf->SetFont('Arial', 'B', 9);
            $pdf->MultiCell(
                0,
                6,
                $pdf->encode('Datos del emisor incompletos: ' . implode(', ', $faltantes) . '. Completalos en la configuración fiscal de la empresa.'),
                1,
                'L',
                true,
            );
            $pdf->SetTextColor(30, 30, 30);
            $pdf->Ln(1);
        }

        $this->datosComprobante($pdf, $header);
        $this->datosCliente($pdf, $cliente);
        $this->renglones($pdf, $renglones, (string) ($header['moneda'] ?? 'PES'));
        $this->totales($pdf, $header);
        $this->pie($pdf, $comprobante['qr_url'] ?? '');

        return $pdf->Output('S');
    }

    /** @param array<string,mixed> $emisor @param array<string,mixed> $header */
    private function encabezado(FPDF $pdf, array $emisor, array $header): void
    {
        $pdf->SetFillColor(25, 48, 72);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(0, 11, $pdf->encode($this->nombreEmisor($emisor)), 0, 1, 'L', true);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 9, $pdf->encode(strtoupper((string) ($header['tipo_label'] ?? 'Comprobante')) . ' ' . (string) ($header['numero_visible'] ?? '')), 0, 1, 'L', true);
        $pdf->SetTextColor(30, 30, 30);
        $pdf->SetFont('Arial', '', 8.5);

        $izquierda = [
            'CUIT ' . $this->dato($emisor, 'cuit'),
            'Domicilio: ' . $this->domicilio($emisor),
            'Condición IVA: ' . $this->dato($emisor, 'condicion_iva_label'),
            'Ingresos Brutos: ' . $this->dato($emisor, 'ingresos_brutos'),
            'Inicio de actividades: ' . $this->date($emisor['inicio_actividades'] ?? null),
        ];

        foreach ($izquierda as $linea) {
            $pdf->Cell(0, 4.5, $pdf->encode($linea), 0, 1, 'L');
        }

        $pdf->Ln(2);
    }

    /** @param array<string,mixed> $header */
    private function datosComprobante(FPDF $pdf, array $header): void
    {
        $this->section($pdf, 'Comprobante');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(62, 6, $pdf->encode('Tipo: ' . (string) ($header['tipo_label'] ?? '')), 0, 0, 'L');
        $pdf->Cell(58, 6, $pdf->encode('Punto de venta: ' . str_pad((string) ($header['punto_venta'] ?? ''), 4, '0', STR_PAD_LEFT)), 0, 0, 'L');
        $pdf->Cell(66, 6, $pdf->encode('Número: ' . (string) ($header['numero_visible'] ?? '')), 0, 1, 'L');
        $pdf->Cell(62, 6, $pdf->encode('Fecha: ' . $this->date($header['fecha'] ?? null)), 0, 0, 'L');
        $pdf->Cell(58, 6, $pdf->encode('Moneda: ' . (string) ($header['moneda'] ?? 'PES')), 0, 0, 'L');
        $pdf->Cell(66, 6, $pdf->encode('Cotización: ' . $this->number($header['cotizacion'] ?? 1, 4)), 0, 1, 'L');
        $pdf->Cell(62, 6, $pdf->encode('CAE: ' . (string) ($header['cae'] ?? '')), 0, 0, 'L');
        $pdf->Cell(58, 6, $pdf->encode('Vence: ' . $this->date($header['cae_vencimiento'] ?? null)), 0, 0, 'L');
        $pdf->Cell(66, 6, $pdf->encode('Concepto: ' . (string) ($header['concepto_label'] ?? '')), 0, 1, 'L');
        $pdf->Ln(1);
    }

    /** @param array<string,mixed> $cliente */
    private function datosCliente(FPDF $pdf, array $cliente): void
    {
        $this->section($pdf, 'Receptor');
        $pdf->SetFont('Arial', '', 9);
        $pdf->Cell(0, 6, $pdf->encode('Nombre: ' . (string) ($cliente['nombre'] ?? '')), 0, 1, 'L');
        $documento = trim((string) ($cliente['tipo_documento_label'] ?? '') . ' ' . (string) ($cliente['documento'] ?? ''));

        $pdf->Cell(95, 6, $pdf->encode('Documento: ' . ($documento === '' ? 'Sin dato' : $documento)), 0, 0, 'L');
        $pdf->Cell(0, 6, $pdf->encode('Condición IVA: ' . (string) ($cliente['condicion_iva_label'] ?? 'Sin dato')), 0, 1, 'L');
        $pdf->Ln(1);
    }

    /** @param list<array<string,mixed>> $renglones */
    private function renglones(FPDF $pdf, array $renglones, string $moneda): void
    {
        $this->section($pdf, 'Renglones');
        $widths = [10, 88, 20, 26, 18, 24];
        $this->tableHeader($pdf, $widths, ['#', 'Descripción', 'Cantidad', 'Precio unit.', 'IVA %', 'Importe']);

        foreach ($renglones as $renglon) {
            $this->tableRow($pdf, $widths, [
                (string) ($renglon['secuencia'] ?? ''),
                (string) ($renglon['descripcion'] ?? ''),
                $this->number($renglon['cantidad'] ?? 0, 4),
                $this->number($renglon['precio_unitario'] ?? 0, 4),
                $this->number($renglon['alicuota_porcentaje'] ?? 0, 3),
                $this->money($renglon['importe'] ?? 0, $moneda),
            ], ['L', 'L', 'R', 'R', 'R', 'R']);
        }
        $pdf->Ln(2);
    }

    /** @param array<string,mixed> $header */
    private function totales(FPDF $pdf, array $header): void
    {
        $moneda = (string) ($header['moneda'] ?? 'PES');
        $this->summaryLine($pdf, 'Neto gravado', $this->money($header['imp_neto'] ?? 0, $moneda));
        $this->summaryLine($pdf, 'IVA', $this->money($header['imp_iva'] ?? 0, $moneda));
        if ((float) ($header['imp_trib'] ?? 0) > 0) {
            $this->summaryLine($pdf, 'Tributos', $this->money($header['imp_trib'], $moneda));
        }
        if ((float) ($header['imp_tot_conc'] ?? 0) > 0) {
            $this->summaryLine($pdf, 'No gravado', $this->money($header['imp_tot_conc'], $moneda));
        }
        if ((float) ($header['imp_op_ex'] ?? 0) > 0) {
            $this->summaryLine($pdf, 'Exento', $this->money($header['imp_op_ex'], $moneda));
        }
        $this->summaryLine($pdf, 'TOTAL', $this->money($header['imp_total'] ?? 0, $moneda), true);

        if (($header['observaciones'] ?? null) !== null && $header['observaciones'] !== '') {
            $pdf->Ln(2);
            $pdf->SetFont('Arial', 'I', 8);
            $pdf->MultiCell(0, 4, $pdf->encode('Observaciones: ' . (string) $header['observaciones']), 0, 'L');
        }
    }

    private function pie(FPDF $pdf, string $qrUrl): void
    {
        if ($qrUrl === '') {
            throw new RuntimeException('El comprobante no tiene URL de QR fiscal.');
        }

        if ($pdf->GetY() > 215) {
            $pdf->AddPage();
        }

        $y = $pdf->GetY() + 2;
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetXY(12, $y);
        $pdf->MultiCell(120, 4, $pdf->encode('QR fiscal de ARCA'), 0, 'L');
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetX(12);
        $pdf->MultiCell(120, 4, $pdf->encode('Escaneá el código para verificar el comprobante en el sitio de ARCA. El QR usa el CUIT del certificado con el que fue autorizado.'), 0, 'L');

        $png = (new PngWriter())->write(QrCode::create($qrUrl)->setSize(300)->setMargin(8))->getString();
        $temporal = tempnam(sys_get_temp_dir(), 'facturacion-qr-');
        if ($temporal === false) {
            throw new RuntimeException('No se pudo preparar el archivo temporal del QR fiscal.');
        }

        try {
            if (file_put_contents($temporal, $png) === false) {
                throw new RuntimeException('No se pudo escribir el QR fiscal en el archivo temporal.');
            }
            $pdf->Image($temporal, 160, $y, 30, 30, 'PNG');
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /** @param list<float|int> $widths @param list<string> $headers */
    private function tableHeader(FPDF $pdf, array $widths, array $headers): void
    {
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetFillColor(240, 244, 248);
        foreach ($headers as $index => $header) {
            $pdf->Cell($widths[$index], 6, $pdf->encode($header), 1, 0, 'L', true);
        }
        $pdf->Ln();
        $pdf->SetFont('Arial', '', 8);
    }

    /** @param list<float|int> $widths @param list<string> $values @param list<string> $alignments */
    private function tableRow(FPDF $pdf, array $widths, array $values, array $alignments): void
    {
        if ($pdf->GetY() > 255) {
            $pdf->AddPage();
            $this->tableHeader($pdf, $widths, ['#', 'Descripción', 'Cantidad', 'Precio unit.', 'IVA %', 'Importe']);
        }
        foreach ($values as $index => $value) {
            $pdf->Cell($widths[$index], 6, $this->fit($pdf, (string) $value, (float) $widths[$index] - 2), 1, 0, $alignments[$index] ?? 'L');
        }
        $pdf->Ln();
    }

    private function section(FPDF $pdf, string $title): void
    {
        if ($pdf->GetY() > 250) {
            $pdf->AddPage();
        }
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetFillColor(230, 237, 245);
        $pdf->Cell(0, 7, $pdf->encode($title), 0, 1, 'L', true);
        $pdf->SetFont('Arial', '', 8);
    }

    private function summaryLine(FPDF $pdf, string $label, string $value, bool $bold = false): void
    {
        $pdf->SetFont('Arial', $bold ? 'B' : '', $bold ? 10 : 9);
        $pdf->Cell(120, 6, $pdf->encode($label), 0, 0, 'R');
        $pdf->Cell(55, 6, $pdf->encode($value), 0, 1, 'R');
        $pdf->SetFont('Arial', '', 8);
    }

    /** @param array<string,mixed> $emisor */
    private function nombreEmisor(array $emisor): string
    {
        $nombre = trim((string) ($emisor['nombre_fantasia'] ?? ''));
        if ($nombre !== '') {
            return $nombre . ' - ' . (string) ($emisor['razon_social'] ?? '');
        }

        $razonSocial = trim((string) ($emisor['razon_social'] ?? ''));

        return $razonSocial !== '' ? $razonSocial : 'Emisor sin datos fiscales';
    }

    /** @param array<string,mixed> $emisor */
    private function domicilio(array $emisor): string
    {
        $partes = array_filter([
            trim((string) ($emisor['domicilio'] ?? '')),
            trim((string) ($emisor['localidad'] ?? '')),
            trim((string) ($emisor['provincia'] ?? '')),
            trim((string) ($emisor['codigo_postal'] ?? '')) === '' ? '' : 'CP ' . trim((string) $emisor['codigo_postal']),
        ], static fn (string $parte): bool => $parte !== '');

        return $partes === [] ? 'Sin dato' : implode(', ', $partes);
    }

    /** @param array<string,mixed> $emisor */
    private function dato(array $emisor, string $campo): string
    {
        $valor = trim((string) ($emisor[$campo] ?? ''));

        return $valor === '' ? 'Sin dato' : $valor;
    }

    private function date(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'Sin dato';
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('d/m/Y', $timestamp);
    }

    private function number(mixed $value, int $decimals = 2): string
    {
        return number_format((float) $value, $decimals, ',', '.');
    }

    private function money(mixed $value, string $moneda = 'PES'): string
    {
        $label = ['PES' => 'ARS', 'DOL' => 'USD', 'EUR' => 'EUR'][strtoupper($moneda)] ?? strtoupper($moneda);

        return $label . ' ' . $this->number($value);
    }

    private function fit(FPDF $pdf, string $value, float $width): string
    {
        $text = $pdf->encode($value);
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->GetStringWidth($text . '...') > $width) {
            $text = substr($text, 0, -1);
        }

        return rtrim($text) . '...';
    }
}
