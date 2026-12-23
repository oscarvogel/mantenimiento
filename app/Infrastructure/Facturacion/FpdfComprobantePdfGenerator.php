<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\ComprobantePdfRenderer;
use App\Domain\Facturacion\Decimal;
use App\Domain\Facturacion\TextoEnriquecido;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use FPDF;
use RuntimeException;

/**
 * Comprobante de venta autorizado en PDF, con el QR fiscal de ARCA.
 *
 * Sigue el modelo de factura del cliente: franja superior oscura, letra del
 * comprobante con su código ARCA, datos del emisor, bloque del receptor,
 * renglones con encabezados visibles y totales a la derecha. Una Factura C no
 * discrimina IVA; una Factura A lo muestra desglosado por alícuota.
 *
 * Es un documento fiscal: el encabezado muestra el CUIT legal del emisor y el
 * QR lleva el CUIT del certificado con el que el portal firmó. Si ambos
 * difieren, el PDF se marca como HOMOLOGACIÓN. El texto se codifica a
 * windows-1252 como el resto de los PDF del sistema; el QR viaja como PNG
 * embebido y su archivo temporal se borra siempre.
 */
final class FpdfComprobantePdfGenerator implements ComprobantePdfRenderer
{
    /** Código ARCA del tipo de comprobante: Factura A 01, B 06, C 11 y notas. */
    private const CODIGOS_ARCA = [
        1 => '01',
        2 => '02',
        3 => '03',
        6 => '06',
        7 => '07',
        8 => '08',
        11 => '11',
        12 => '12',
        13 => '13',
        19 => '19',
    ];

    private const LETRAS = [
        1 => 'A',
        2 => 'A',
        3 => 'A',
        6 => 'B',
        7 => 'B',
        8 => 'B',
        11 => 'C',
        12 => 'C',
        13 => 'C',
        19 => 'E',
    ];

    private const MONEDAS = [
        'PES' => 'Pesos',
        'DOL' => 'Dólares',
        'EUR' => 'Euros',
    ];

    public function render(array $comprobante): string
    {
        $qrUrl = (string) ($comprobante['qr_url'] ?? '');
        if ($qrUrl === '') {
            throw new RuntimeException('El comprobante no tiene URL de QR fiscal.');
        }

        $png = (new PngWriter())->write(new QrCode(data: $qrUrl, size: 300, margin: 8))->getString();
        $temporal = tempnam(sys_get_temp_dir(), 'facturacion-qr-');
        if ($temporal === false) {
            throw new RuntimeException('No se pudo preparar el archivo temporal del QR fiscal.');
        }

        try {
            if (file_put_contents($temporal, $png) === false) {
                throw new RuntimeException('No se pudo escribir el QR fiscal en el archivo temporal.');
            }

            // Primera pasada: si el contenido no entra en una página, se
            // vuelve a generar con la numeración de página activada. No se
            // numera un comprobante de una sola página.
            $pdf = $this->construir($comprobante, $temporal, false);
            $contenido = $pdf->Output('S');

            if ($pdf->PageNo() > 1) {
                $pdf = $this->construir($comprobante, $temporal, true);
                $contenido = $pdf->Output('S');
            }

            return $contenido;
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /** @param array<string,mixed> $comprobante */
    private function construir(array $comprobante, string $qrPath, bool $numerarPaginas): FPDF
    {
        $header = $comprobante['comprobante'] ?? [];
        $emisor = $comprobante['emisor'] ?? [];
        $cliente = $header['cliente'] ?? [];
        $renglones = $header['renglones'] ?? [];
        $faltantes = $comprobante['faltantes'] ?? [];

        $pdf = new class ('P', 'mm', 'A4') extends FPDF {
            /** @var callable|null */
            public $encabezado = null;

            /** @var callable|null */
            public $pie = null;

            public function Header(): void
            {
                if ($this->encabezado !== null) {
                    ($this->encabezado)();
                }
            }

            public function Footer(): void
            {
                if ($this->pie !== null) {
                    ($this->pie)();
                }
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
        $pdf->SetMargins(10, 10, 10);
        // Deja libre el pie con el QR y el CAE.
        $pdf->SetAutoPageBreak(true, 44);
        $pdf->AliasNbPages();
        $pdf->encabezado = function () use ($pdf, $emisor, $header): void {
            $this->encabezado($pdf, $emisor, $header);
        };
        $pdf->pie = function () use ($pdf, $header, $qrPath, $numerarPaginas): void {
            $this->pie($pdf, $header, $qrPath, $numerarPaginas);
        };

        $pdf->AddPage();

        if (($comprobante['homologacion'] ?? false) === true) {
            $pdf->SetFillColor(255, 237, 213);
            $pdf->SetTextColor(154, 52, 18);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(0, 8, $pdf->encode('HOMOLOGACIÓN - Comprobante de prueba'), 1, 1, 'C', true);
            $pdf->SetFont('Arial', '', 7.5);
            $pdf->Cell(0, 4.5, $pdf->encode('El CUIT del certificado no coincide con el CUIT legal del emisor. No válido como comprobante de producción.'), 0, 1, 'L');
            $pdf->SetTextColor(30, 30, 30);
            $pdf->Ln(1);
        }

        if ($faltantes !== []) {
            $pdf->SetFillColor(255, 248, 220);
            $pdf->SetTextColor(133, 77, 14);
            $pdf->SetFont('Arial', 'B', 8.5);
            $pdf->MultiCell(
                0,
                5.5,
                $pdf->encode('Datos del emisor incompletos: ' . implode(', ', $faltantes) . '. Completalos en la configuración fiscal de la empresa.'),
                1,
                'L',
                true,
            );
            $pdf->SetTextColor(30, 30, 30);
            $pdf->Ln(1);
        }

        $this->bloqueCliente($pdf, $cliente, $header);
        if ((int) ($header['tipo_comprobante'] ?? 0) === 19) {
            $this->bloqueExportacion($pdf, $header);
        }
        $this->renglones($pdf, $renglones, $header);

        if (($header['observaciones'] ?? null) !== null && $header['observaciones'] !== '') {
            $this->observaciones($pdf, (string) $header['observaciones']);
        }

        // Los totales van una sola vez, anclados al pie de la última página.
        // Si los renglones llegaron hasta ese espacio, se abre una página
        // nueva y los totales quedan al fondo de esa página.
        $this->totales($pdf, $header, $renglones);

        return $pdf;
    }

    /**
     * Encabezado fiscal del comprobante. Se repite en cada página porque lo
     * dibuja `Header()` de FPDF.
     *
     * @param array<string,mixed> $emisor
     * @param array<string,mixed> $header
     */
    private function encabezado(FPDF $pdf, array $emisor, array $header): void
    {
        // Franja superior oscura con la línea dorada del modelo.
        $pdf->SetFillColor(22, 45, 74);
        $pdf->Rect(0, 0, 210, 6.5, 'F');
        $pdf->SetFillColor(214, 178, 66);
        $pdf->Rect(0, 6.5, 210, 0.8, 'F');

        $tipo = (int) ($header['tipo_comprobante'] ?? 0);
        $letra = $this->letra($tipo, (string) ($header['tipo_label'] ?? ''));
        $codigo = self::CODIGOS_ARCA[$tipo] ?? '';

        // Bloque izquierdo: razón social y domicilio del emisor.
        $pdf->SetTextColor(20, 30, 45);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->SetXY(10, 10.5);
        $pdf->Cell(90, 6, $pdf->encode($this->razonSocial($emisor)), 0, 2, 'L');
        $pdf->SetFont('Arial', '', 7.5);
        $pdf->SetTextColor(60, 70, 82);
        $pdf->SetX(10);
        $pdf->Cell(90, 4.5, $pdf->encode('Domicilio Comercial: ' . $this->dato($emisor, 'domicilio')), 0, 2, 'L');
        $pdf->SetX(10);
        $pdf->Cell(90, 4.5, $pdf->encode($this->localidadProvincia($emisor)), 0, 2, 'L');
        $pdf->SetX(10);
        $pdf->Cell(90, 4.5, $pdf->encode('Condición frente al IVA: ' . $this->dato($emisor, 'condicion_iva_label')), 0, 2, 'L');

        // Recuadro central con la letra y el código ARCA.
        $pdf->SetDrawColor(200, 208, 216);
        $pdf->SetLineWidth(0.3);
        $pdf->Rect(102, 9.5, 40, 27);
        $pdf->SetTextColor(20, 30, 45);
        $pdf->SetFont('Arial', 'B', 26);
        $pdf->SetXY(102, 10.5);
        $pdf->Cell(40, 15, $letra, 0, 0, 'C');
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetXY(102, 29);
        $pdf->Cell(40, 5, $pdf->encode('COD.' . $codigo), 0, 0, 'C');

        // Bloque derecho: Original, tipo, número, fecha y datos del emisor.
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(120, 130, 140);
        $pdf->SetXY(144, 9);
        $pdf->Cell(56, 4, $pdf->encode('Original'), 0, 2, 'R');
        $pdf->SetTextColor(20, 30, 45);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->SetX(144);
        $pdf->Cell(56, 7, $pdf->encode($this->nombreComprobante((string) ($header['tipo_label'] ?? 'Comprobante'))), 0, 2, 'R');
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetX(144);
        $pdf->Cell(56, 5, $pdf->encode('Nro: ' . $this->numeroCompleto($header)), 0, 2, 'R');
        $pdf->SetFont('Arial', '', 7.5);
        foreach ([
            'Fecha: ' . $this->fecha($header['fecha'] ?? null),
            'CUIT: ' . $this->dato($emisor, 'cuit'),
            'IIBB: ' . $this->dato($emisor, 'ingresos_brutos'),
            'Inicio actividades: ' . $this->fecha($emisor['inicio_actividades'] ?? null),
        ] as $linea) {
            $pdf->SetX(144);
            $pdf->Cell(56, 4.5, $pdf->encode($linea), 0, 2, 'R');
        }

        // La divisoria queda debajo del último renglón del bloque derecho
        // (Inicio actividades) y no lo atraviesa.
        $pdf->SetDrawColor(225, 230, 236);
        $pdf->Line(10, 45, 200, 45);
        $pdf->SetY(47.5);
    }

    /** @param array<string,mixed> $cliente @param array<string,mixed> $header */
    private function bloqueCliente(FPDF $pdf, array $cliente, array $header): void
    {
        if ((int) ($header['tipo_comprobante'] ?? 0) === 19) {
            $this->bloqueClienteExportacion($pdf, $cliente, $header);

            return;
        }

        $documento = trim((string) ($cliente['documento'] ?? ''));
        $tipoDocumento = trim((string) ($cliente['tipo_documento_label'] ?? ''));
        $documentoLabel = $tipoDocumento !== '' ? $tipoDocumento : 'Documento';
        $direccion = trim((string) ($cliente['direccion'] ?? ''));
        $localidad = trim((string) ($cliente['localidad'] ?? ''));
        $provincia = trim((string) ($cliente['provincia'] ?? ''));
        $condicionIva = trim((string) ($cliente['condicion_iva_label'] ?? ''));
        $periodo = $this->periodoServicio($header);
        $vencimientoPago = $this->fecha($header['fecha_vencimiento_pago'] ?? null);
        $conceptoServicio = in_array((int) ($header['concepto'] ?? 1), [2, 3], true);

        $filas = 1;
        $filas += ($direccion !== '' || $documento !== '') ? 1 : 0;
        $filas += ($localidad !== '' || $provincia !== '') ? 1 : 0;
        $filas += $condicionIva !== '' ? 1 : 0;
        $filas += ($conceptoServicio && ($periodo !== '' || $vencimientoPago !== '')) ? 1 : 0;

        $alto = 7 + ($filas - 1) * 6 + 2;
        $y = $pdf->GetY();

        $pdf->SetFillColor(246, 248, 251);
        $pdf->SetDrawColor(225, 230, 236);
        $pdf->SetLineWidth(0.2);
        $pdf->Rect(10, $y, 190, $alto, 'DF');

        $pdf->SetTextColor(30, 40, 52);
        $fila = $y + 1;

        // Cliente: rótulo, código y nombre.
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(110, 120, 132);
        $pdf->SetXY(13, $fila + 1.4);
        $pdf->Cell(16, 4, $pdf->encode('Cliente'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(18, 4, $pdf->encode('[' . str_pad((string) ($cliente['id'] ?? ''), 5, '0', STR_PAD_LEFT) . ']'), 0, 0, 'L');
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(20, 30, 45);
        $pdf->Cell(140, 4, $pdf->encode((string) ($cliente['nombre'] ?? 'Consumidor final')), 0, 0, 'L');

        $fila += 7;

        if ($direccion !== '' || $documento !== '') {
            if ($direccion !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 20, 'Dirección:', $direccion);
            }
            if ($documento !== '') {
                $this->parEtiquetaValor($pdf, 124, $fila, 20, $documentoLabel . ':', $documento);
            }
            $fila += 6;
        }

        if ($localidad !== '' || $provincia !== '') {
            if ($localidad !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 20, 'Localidad:', $localidad);
            }
            if ($provincia !== '') {
                $this->parEtiquetaValor($pdf, 124, $fila, 20, 'Provincia:', $provincia);
            }
            $fila += 6;
        }

        if ($condicionIva !== '') {
            $this->parEtiquetaValor($pdf, 124, $fila, 20, 'IVA:', $condicionIva);
            $fila += 6;
        }

        if ($conceptoServicio && ($periodo !== '' || $vencimientoPago !== '')) {
            if ($periodo !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 26, 'Período facturado:', $periodo);
            }
            if ($vencimientoPago !== 'Sin dato') {
                $this->parEtiquetaValor($pdf, 124, $fila, 26, 'Vencimiento de pago:', $vencimientoPago);
            }
        }

        $pdf->SetY($y + $alto + 5);
    }

    /** @param array<string,mixed> $cliente @param array<string,mixed> $header */
    private function bloqueClienteExportacion(FPDF $pdf, array $cliente, array $header): void
    {
        $exportacion = is_array($header['exportacion'] ?? null) ? $header['exportacion'] : [];
        $condicionIva = trim((string) ($cliente['condicion_iva_label'] ?? ''));
        $direccion = trim((string) ($exportacion['domicilio_cliente'] ?? ''));
        if ($direccion === '') {
            $direccion = trim((string) ($cliente['direccion'] ?? ''));
        }

        $paisCodigo = trim((string) ($exportacion['dst_cmp'] ?? ''));
        $paisNombre = trim((string) ($exportacion['dst_cmp_nombre'] ?? ''));
        $pais = $paisNombre;
        if ($paisCodigo !== '') {
            $pais = $pais === '' ? 'Código ' . $paisCodigo : $pais . ' (código ' . $paisCodigo . ')';
        }

        $documento = trim((string) ($cliente['documento'] ?? ''));
        $tipoDocumento = trim((string) ($cliente['tipo_documento_label'] ?? ''));
        $documentoLabel = $tipoDocumento !== '' ? $tipoDocumento : 'Documento';
        $cuitPais = trim((string) ($exportacion['cuit_pais_cliente'] ?? ''));
        $idImpositivo = trim((string) ($exportacion['id_impositivo'] ?? ''));

        $filaPais = $pais !== '' || $condicionIva !== '';
        $filaDomicilio = $direccion !== '' || $documento !== '';
        $filaIdentificadores = $cuitPais !== '' || $idImpositivo !== '';
        $filas = 1 + (int) $filaPais + (int) $filaDomicilio + (int) $filaIdentificadores;
        $alto = 7 + ($filas - 1) * 6 + 2;
        $y = $pdf->GetY();

        $pdf->SetFillColor(246, 248, 251);
        $pdf->SetDrawColor(225, 230, 236);
        $pdf->SetLineWidth(0.2);
        $pdf->Rect(10, $y, 190, $alto, 'DF');

        $pdf->SetTextColor(30, 40, 52);
        $fila = $y + 1;

        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(110, 120, 132);
        $pdf->SetXY(13, $fila + 1.4);
        $pdf->Cell(16, 4, $pdf->encode('Cliente'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(18, 4, $pdf->encode('[' . str_pad((string) ($cliente['id'] ?? ''), 5, '0', STR_PAD_LEFT) . ']'), 0, 0, 'L');
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetTextColor(20, 30, 45);
        $pdf->Cell(140, 4, $pdf->encode((string) ($cliente['nombre'] ?? '')), 0, 0, 'L');
        $fila += 7;

        if ($filaPais) {
            if ($pais !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 26, 'País destino:', $pais);
            }
            if ($condicionIva !== '') {
                $this->parEtiquetaValor($pdf, 110, $fila, 20, 'IVA:', $condicionIva);
            }
            $fila += 6;
        }

        if ($filaDomicilio) {
            if ($direccion !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 22, 'Domicilio:', $direccion);
            }
            if ($documento !== '') {
                $this->parEtiquetaValor($pdf, 110, $fila, 20, $documentoLabel . ':', $documento);
            }
            $fila += 6;
        }

        if ($filaIdentificadores) {
            if ($cuitPais !== '') {
                $this->parEtiquetaValor($pdf, 13, $fila, 22, 'CUIT país:', $cuitPais);
            }
            if ($idImpositivo !== '') {
                $this->parEtiquetaValor($pdf, 110, $fila, 26, 'Id. impositivo:', $idImpositivo);
            }
        }

        $pdf->SetY($y + $alto + 5);
    }

    /** @param array<string,mixed> $header */
    private function bloqueExportacion(FPDF $pdf, array $header): void
    {
        $exportacion = is_array($header['exportacion'] ?? null) ? $header['exportacion'] : [];
        $tipoLabel = trim((string) ($exportacion['tipo_expo_label'] ?? ''));
        if ($tipoLabel === '' && isset($exportacion['tipo_expo'])) {
            $tipoLabel = match ((int) $exportacion['tipo_expo']) {
                1 => 'Bienes',
                2 => 'Servicios',
                4 => 'Otros',
                default => 'Sin dato',
            };
        }
        $formaPago = trim((string) ($exportacion['forma_pago'] ?? ''));
        $incoterms = trim((string) ($exportacion['incoterms'] ?? ''));
        $incotermsDs = trim((string) ($exportacion['incoterms_ds'] ?? ''));
        $incotermsTexto = $incoterms;
        if ($incotermsTexto !== '' && $incotermsDs !== '') {
            $incotermsTexto .= ' - ' . $incotermsDs;
        } elseif ($incotermsTexto === '') {
            $incotermsTexto = $incotermsDs !== '' ? $incotermsDs : 'Sin dato';
        }
        $idioma = trim((string) ($exportacion['idioma_label'] ?? ''));
        if ($idioma === '' && isset($exportacion['idioma_cbte'])) {
            $idioma = match ((int) $exportacion['idioma_cbte']) {
                1 => 'Español',
                2 => 'Inglés',
                3 => 'Portugués',
                default => 'Sin dato',
            };
        }
        $fechaPago = $this->fecha($exportacion['fecha_pago'] ?? null);

        $filas = [
            ['Tipo de exportación', $tipoLabel === '' ? 'Sin dato' : $tipoLabel, 'Forma de pago', $formaPago === '' ? 'Sin dato' : $formaPago],
            ['Incoterms', $incotermsTexto, 'Idioma', $idioma === '' ? 'Sin dato' : $idioma],
        ];
        if ($fechaPago !== 'Sin dato') {
            $filas[] = ['Fecha de pago', $fechaPago, '', ''];
        }

        $alto = 9 + count($filas) * 6;
        $this->asegurarEspacio($pdf, $alto + 3);
        $y = $pdf->GetY();

        $pdf->SetFillColor(246, 248, 251);
        $pdf->SetDrawColor(225, 230, 236);
        $pdf->SetLineWidth(0.2);
        $pdf->Rect(10, $y, 190, $alto, 'DF');

        $pdf->SetTextColor(20, 30, 45);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetXY(13, $y + 1.5);
        $pdf->Cell(180, 4, $pdf->encode('Exportación'), 0, 0, 'L');

        $fila = $y + 7;
        foreach ($filas as $datos) {
            $this->parEtiquetaValor($pdf, 13, $fila, 38, $datos[0] . ':', $datos[1]);
            if ($datos[2] !== '') {
                $this->parEtiquetaValor($pdf, 110, $fila, 28, $datos[2] . ':', $datos[3]);
            }
            $fila += 6;
        }

        $pdf->SetY($y + $alto + 5);
    }

    /**
     * @param list<array<string,mixed>> $renglones
     * @param array<string,mixed> $header
     */
    private function renglones(FPDF $pdf, array $renglones, array $header): void
    {
        $tipo = (int) ($header['tipo_comprobante'] ?? 0);
        $esExportacion = $tipo === 19;
        $discriminaIva = $this->discriminaIva($tipo);

        if ($esExportacion) {
            $columnas = [
                ['Código', 16, 'L'],
                ['Descripción', 60, 'L'],
                ['UM', 12, 'R'],
                ['Cantidad', 18, 'R'],
                ['Precio', 24, 'R'],
                ['Bonif.', 20, 'R'],
                ['Importe', 40, 'R'],
            ];
        } elseif ($discriminaIva) {
            $columnas = [['Código', 13, 'L'], ['Descripción', 77, 'L'], ['Cantidad', 20, 'R'], ['Precio', 28, 'R'], ['IVA %', 15, 'R'], ['Importe', 37, 'R']];
        } else {
            $columnas = [['Código', 13, 'L'], ['Descripción', 95, 'L'], ['Cantidad', 22, 'R'], ['Precio', 28, 'R'], ['Importe', 32, 'R']];
        }

        $this->asegurarEspacio($pdf, 18);
        $this->encabezadoTabla($pdf, $columnas);

        foreach ($renglones as $renglon) {
            $this->filaRenglon($pdf, $columnas, $renglon, $discriminaIva, $esExportacion);
        }
    }

    /**
     * Encabezados visibles de la tabla: en el modelo de referencia quedaron
     * invisibles y no se repite ese error.
     *
     * @param list<array{0:string,1:float,2:string}> $columnas
     */
    private function encabezadoTabla(FPDF $pdf, array $columnas): void
    {
        $x = 10;
        $y = $pdf->GetY();
        $ancho = 0;
        foreach ($columnas as $columna) {
            $ancho += $columna[1];
        }

        $pdf->SetFillColor(22, 45, 74);
        $pdf->Rect($x, $y, $ancho, 7, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 7.5);
        foreach ($columnas as $columna) {
            $pdf->SetXY($x, $y);
            $pdf->Cell($columna[1], 7, $pdf->encode($columna[0]), 0, 0, $columna[2]);
            $x += $columna[1];
        }

        $pdf->SetY($y + 7);
        $pdf->SetTextColor(30, 40, 52);
        $pdf->SetFont('Arial', '', 8);
    }

    /**
     * Dibuja un renglón con su descripción enriquecida. Si la descripción no
     * entra en la página, se dibuja en fragmentos: las columnas numéricas van
     * solo en el primero y cada fragmento cierra con su separador.
     *
     * @param list<array{0:string,1:float,2:string}> $columnas
     * @param array<string,mixed> $renglon
     */
    private function filaRenglon(
        FPDF $pdf,
        array $columnas,
        array $renglon,
        bool $discriminaIva,
        bool $esExportacion = false,
    ): void {
        $descripcion = (string) ($renglon['descripcion'] ?? '');
        $anchoTexto = $columnas[1][1] - 2;

        $lineasLogicas = TextoEnriquecido::desde($descripcion)->lineas();
        if ($lineasLogicas === []) {
            $lineasLogicas = [[]];
        }
        $visuales = $this->envolver($pdf, $lineasLogicas, $anchoTexto, 8.0);
        $total = count($visuales);

        $x = 10;
        $posiciones = [];
        $anchoTabla = 0;
        foreach ($columnas as $columna) {
            $posiciones[] = $x;
            $x += $columna[1];
            $anchoTabla += $columna[1];
        }

        if ($esExportacion) {
            $valores = [
                (string) ($renglon['umed'] ?? ''),
                $this->cantidad($renglon['cantidad'] ?? 0),
                $this->importe($renglon['precio_unitario'] ?? 0),
                $this->importe($renglon['bonificacion'] ?? 0),
                $this->importe($renglon['importe'] ?? 0),
            ];
            $codigoRenglon = trim((string) ($renglon['codigo_exportacion'] ?? ''));
            if ($codigoRenglon === '') {
                $codigoRenglon = (string) ($renglon['secuencia'] ?? '');
            }
        } else {
            $valores = [
                $this->cantidad($renglon['cantidad'] ?? 0),
                $this->importe($renglon['precio_unitario'] ?? 0),
            ];
            if ($discriminaIva) {
                $valores[] = $this->porcentaje($renglon['alicuota_porcentaje'] ?? 0);
            }
            $valores[] = $this->importe($renglon['importe'] ?? 0);
            $codigoRenglon = (string) ($renglon['secuencia'] ?? '');
        }

        // Espacio útil de una página nueva luego del encabezado fiscal (y=47.5
        // en `encabezado()`) y del encabezado de tabla (7 mm).
        $altoPaginaNueva = ($pdf->GetPageHeight() - 44) - 54.5;

        $indice = 0;
        $primerFragmento = true;
        $movidoEntero = false;

        while ($indice < $total) {
            $sumaRestante = 0.0;
            for ($i = $indice; $i < $total; $i++) {
                $sumaRestante += $visuales[$i]['alto'];
            }
            $altoRestante = $sumaRestante + 2.4;
            if ($primerFragmento) {
                $altoRestante = max(7, $altoRestante);
            }

            $disponible = ($pdf->GetPageHeight() - 44) - $pdf->GetY();

            if ($altoRestante <= $disponible) {
                $this->dibujarFragmento(
                    $pdf,
                    $columnas,
                    $posiciones,
                    $anchoTabla,
                    array_slice($visuales, $indice),
                    $altoRestante,
                    $valores,
                    $codigoRenglon,
                    $primerFragmento,
                    $primerFragmento,
                );

                break;
            }

            // El renglón entra en una página nueva: se mueve entero, como siempre.
            if ($primerFragmento && ! $movidoEntero && $altoRestante <= $altoPaginaNueva) {
                $pdf->AddPage();
                $this->encabezadoTabla($pdf, $columnas);
                $movidoEntero = true;

                continue;
            }

            // Fragmentar: tantas líneas visuales como entren en el espacio útil.
            $cantidad = 0;
            $suma = 0.0;
            while ($indice + $cantidad < $total && $suma + $visuales[$indice + $cantidad]['alto'] + 2.4 <= $disponible) {
                $suma += $visuales[$indice + $cantidad]['alto'];
                $cantidad++;
            }

            if ($cantidad === 0) {
                $pdf->AddPage();
                $this->encabezadoTabla($pdf, $columnas);

                continue;
            }

            $this->dibujarFragmento(
                $pdf,
                $columnas,
                $posiciones,
                $anchoTabla,
                array_slice($visuales, $indice, $cantidad),
                $suma + 2.4,
                $valores,
                $codigoRenglon,
                $primerFragmento,
                false,
            );

            $indice += $cantidad;
            $primerFragmento = false;

            if ($indice < $total) {
                $pdf->AddPage();
                $this->encabezadoTabla($pdf, $columnas);
            }
        }
    }

    /**
     * Dibuja un fragmento del renglón: la descripción con formato, alineada
     * por línea base, y el separador al cierre del fragmento.
     *
     * @param list<array{0:string,1:float,2:string}> $columnas
     * @param list<float> $posiciones
     * @param list<array{segmentos:list<array{texto:string,estilo:string,pt:float}>,alto:float,maxPt:float}> $lineasVisuales
     * @param list<string> $valores
     */
    private function dibujarFragmento(
        FPDF $pdf,
        array $columnas,
        array $posiciones,
        float $anchoTabla,
        array $lineasVisuales,
        float $alto,
        array $valores,
        string $secuencia,
        bool $primerFragmento,
        bool $renglonCompletoEnEsteFragmento,
    ): void {
        $y = $pdf->GetY();

        $pdf->SetDrawColor(226, 231, 237);
        $pdf->SetTextColor(30, 40, 52);

        if ($primerFragmento) {
            $altoNumerico = $renglonCompletoEnEsteFragmento
                ? $alto
                : max(7, $lineasVisuales[0]['alto'] ?? 7);

            // Código = número de renglón.
            $pdf->SetFont('Arial', '', 8);
            $pdf->SetXY($posiciones[0], $y);
            $pdf->Cell($columnas[0][1], $altoNumerico, $pdf->encode($secuencia), 0, 0, 'L');

            $indice = 2;
            foreach ($valores as $valor) {
                $pdf->SetFont('Arial', '', 8);
                $pdf->SetXY($posiciones[$indice], $y);
                $pdf->Cell($columnas[$indice][1], $altoNumerico, $pdf->encode($valor), 0, 0, 'R');
                $indice++;
            }
        }

        $yLinea = $y;
        foreach ($lineasVisuales as $linea) {
            $this->dibujarLineaVisual(
                $pdf,
                $linea,
                $posiciones[1] + 1,
                $yLinea + $linea['alto'] / 2 + ($linea['maxPt'] / 2.835) * 0.35,
            );
            $yLinea += $linea['alto'];
        }

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetDrawColor(226, 231, 237);
        $pdf->Line(10, $y + $alto, 10 + $anchoTabla, $y + $alto);
        $pdf->SetY($y + $alto);
    }

    /**
     * Observaciones del usuario con formato, a ancho completo y antes de los
     * totales. El encabezado fiscal se repite en cada página por `Header()`.
     */
    private function observaciones(FPDF $pdf, string $observaciones): void
    {
        $texto = TextoEnriquecido::desde($observaciones);
        if ($texto->esVacio()) {
            return;
        }

        $visuales = $this->envolver($pdf, $texto->lineas(), 190.0, 7.5);

        $this->asegurarEspacio($pdf, 11);
        $pdf->Ln(2);
        $pdf->SetFont('Arial', '', 7.5);
        $pdf->SetTextColor(80, 90, 100);
        $pdf->Cell(0, 4.5, $pdf->encode('Observaciones:'), 0, 1, 'L');
        $pdf->SetTextColor(30, 30, 30);

        foreach ($visuales as $linea) {
            if ($pdf->GetY() + $linea['alto'] > $pdf->GetPageHeight() - 44) {
                $pdf->AddPage();
            }

            $y = $pdf->GetY();
            $this->dibujarLineaVisual(
                $pdf,
                $linea,
                10,
                $y + $linea['alto'] / 2 + ($linea['maxPt'] / 2.835) * 0.35,
            );
            $pdf->SetY($y + $linea['alto']);
        }

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(30, 30, 30);
    }

    /**
     * @param array{segmentos:list<array{texto:string,estilo:string,pt:float}>,alto:float,maxPt:float} $linea
     */
    private function dibujarLineaVisual(FPDF $pdf, array $linea, float $xInicio, float $baseline): void
    {
        $x = $xInicio;
        foreach ($linea['segmentos'] as $segmento) {
            $pdf->SetFont('Arial', $segmento['estilo'], $segmento['pt']);
            $ancho = $pdf->GetStringWidth($pdf->encode($segmento['texto']));
            $pdf->Text($x, $baseline, $pdf->encode($segmento['texto']));
            $x += $ancho;
        }
    }

    /**
     * Envuelve las líneas lógicas del texto enriquecido al ancho dado,
     * cortando por palabras (y por caracteres una palabra más ancha que la
     * columna), con la fuente real de cada run.
     *
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineasLogicas
     * @return list<array{segmentos:list<array{texto:string,estilo:string,pt:float}>,alto:float,maxPt:float}>
     */
    private function envolver(FPDF $pdf, array $lineasLogicas, float $anchoMax, float $basePt): array
    {
        $visuales = [];

        foreach ($lineasLogicas as $lineaLogica) {
            $segmentos = [];
            $anchoActual = 0.0;
            $pendientes = [];
            $anchoPendiente = 0.0;

            $cerrarLinea = function (bool $forzarVacia = false) use (&$visuales, &$segmentos, &$anchoActual, &$pendientes, &$anchoPendiente, $basePt): void {
                if ($segmentos === [] && ! $forzarVacia) {
                    $pendientes = [];
                    $anchoPendiente = 0.0;

                    return;
                }

                $maxPt = $basePt;
                foreach ($segmentos as $segmento) {
                    $maxPt = max($maxPt, $segmento['pt']);
                }

                $visuales[] = [
                    'segmentos' => $segmentos,
                    'alto' => round(max(4.4, $maxPt * 0.55), 1),
                    'maxPt' => $maxPt,
                ];
                $segmentos = [];
                $anchoActual = 0.0;
                $pendientes = [];
                $anchoPendiente = 0.0;
            };

            $tokens = [];
            foreach ($lineaLogica as $run) {
                [$estilo, $pt] = $this->estiloRun($run, $basePt);
                $textoRun = str_replace("\t", ' ', $run['texto']);
                if (preg_match_all('/[^ ]+| +/u', $textoRun, $coincidencias) > 0) {
                    foreach ($coincidencias[0] as $parte) {
                        $tokens[] = [
                            'texto' => $parte,
                            'espacio' => str_starts_with($parte, ' '),
                            'estilo' => $estilo,
                            'pt' => $pt,
                        ];
                    }
                } elseif ($textoRun !== '') {
                    $tokens[] = ['texto' => $textoRun, 'espacio' => false, 'estilo' => $estilo, 'pt' => $pt];
                }
            }

            foreach ($tokens as $token) {
                if ($token['espacio']) {
                    if ($segmentos !== []) {
                        $pendientes[] = ['texto' => $token['texto'], 'estilo' => $token['estilo'], 'pt' => $token['pt']];
                        $anchoPendiente += $this->anchoSegmento($pdf, $token['texto'], $token['estilo'], $token['pt']);
                    }

                    continue;
                }

                $anchoPalabra = $this->anchoSegmento($pdf, $token['texto'], $token['estilo'], $token['pt']);

                if ($segmentos !== [] && $anchoActual + $anchoPendiente + $anchoPalabra > $anchoMax) {
                    $cerrarLinea();
                }

                if ($segmentos === []) {
                    $pendientes = [];
                    $anchoPendiente = 0.0;

                    $restante = $token['texto'];
                    while ($restante !== '') {
                        $anchoRestante = $this->anchoSegmento($pdf, $restante, $token['estilo'], $token['pt']);
                        if ($anchoRestante <= $anchoMax) {
                            $this->agregarSegmento($segmentos, $restante, $token['estilo'], $token['pt']);
                            $anchoActual += $anchoRestante;
                            break;
                        }

                        $prefijo = $this->prefijoQueEntra($pdf, $restante, $token['estilo'], $token['pt'], $anchoMax);
                        $this->agregarSegmento($segmentos, $prefijo, $token['estilo'], $token['pt']);
                        $anchoActual += $this->anchoSegmento($pdf, $prefijo, $token['estilo'], $token['pt']);
                        $cerrarLinea();
                        $restante = mb_substr($restante, mb_strlen($prefijo));
                    }

                    continue;
                }

                foreach ($pendientes as $pendiente) {
                    $this->agregarSegmento($segmentos, $pendiente['texto'], $pendiente['estilo'], $pendiente['pt']);
                }
                $anchoActual += $anchoPendiente;
                $pendientes = [];
                $anchoPendiente = 0.0;

                $this->agregarSegmento($segmentos, $token['texto'], $token['estilo'], $token['pt']);
                $anchoActual += $anchoPalabra;
            }

            $cerrarLinea(true);
        }

        return $visuales;
    }

    /**
     * @param array{negrita:bool,cursiva:bool,subrayado:bool,tamano:?int} $run
     * @return array{0:string,1:float}
     */
    private function estiloRun(array $run, float $basePt): array
    {
        $estilo = '';
        if ($run['negrita']) {
            $estilo .= 'B';
        }
        if ($run['cursiva']) {
            $estilo .= 'I';
        }
        if ($run['subrayado']) {
            $estilo .= 'U';
        }

        $pt = $run['tamano'] === null
            ? $basePt
            : round($run['tamano'] * $basePt / 14, 1);

        return [$estilo, $pt];
    }

    private function anchoSegmento(FPDF $pdf, string $texto, string $estilo, float $pt): float
    {
        $pdf->SetFont('Arial', $estilo, $pt);

        return $pdf->GetStringWidth($pdf->encode($texto));
    }

    /** @param list<array{texto:string,estilo:string,pt:float}> $segmentos */
    private function agregarSegmento(array &$segmentos, string $texto, string $estilo, float $pt): void
    {
        if ($texto === '') {
            return;
        }

        $ultimo = $segmentos === [] ? null : $segmentos[array_key_last($segmentos)];
        if ($ultimo !== null && $ultimo['estilo'] === $estilo && $ultimo['pt'] === $pt) {
            $segmentos[array_key_last($segmentos)]['texto'] .= $texto;

            return;
        }

        $segmentos[] = ['texto' => $texto, 'estilo' => $estilo, 'pt' => $pt];
    }

    private function prefijoQueEntra(FPDF $pdf, string $texto, string $estilo, float $pt, float $anchoMax): string
    {
        $entra = '';
        $longitud = mb_strlen($texto);
        for ($i = 0; $i < $longitud; $i++) {
            $candidato = $entra . mb_substr($texto, $i, 1);
            if ($entra !== '' && $this->anchoSegmento($pdf, $candidato, $estilo, $pt) > $anchoMax) {
                break;
            }
            $entra = $candidato;
        }

        return $entra === '' ? mb_substr($texto, 0, 1) : $entra;
    }

    /**
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $renglones
     */
    private function totales(FPDF $pdf, array $header, array $renglones): void
    {
        $moneda = (string) ($header['moneda'] ?? 'PES');
        $lineas = $this->lineasTotales($header, $renglones);

        $alto = 4.5 + ($moneda !== 'PES' ? 4.5 : 0);
        foreach ($lineas as $linea) {
            $alto += $linea['destacado'] ? 8.0 : 6.0;
        }

        $fondo = $pdf->GetPageHeight() - 10.0;
        $tope = $fondo - $alto;

        if ($pdf->GetY() + 2.0 > $tope) {
            $pdf->AddPage();
        }

        $pdf->SetAutoPageBreak(false);
        $pdf->SetY($tope);

        foreach ($lineas as $linea) {
            $this->lineaTotal($pdf, $linea['etiqueta'], $linea['valor'], $linea['destacado']);
        }

        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(90, 100, 112);
        $y = $pdf->GetY();
        $pdf->SetXY(110, $y);
        $pdf->Cell(55, 4.5, $pdf->encode('Moneda: ' . (self::MONEDAS[$moneda] ?? $moneda)), 0, 0, 'L');
        $y += 4.5;
        if ($moneda !== 'PES') {
            $pdf->SetXY(110, $y);
            $pdf->Cell(90, 4.5, $pdf->encode('Cotización: ' . $this->cotizacion($header['cotizacion'] ?? 1)), 0, 0, 'L');
            $y += 4.5;
        }
        $pdf->SetY($y);
        $pdf->SetAutoPageBreak(true, 44);
        $pdf->SetTextColor(30, 40, 52);
        $pdf->SetFont('Arial', '', 8);
    }

    /**
     * @param array<string,mixed> $header
     * @param list<array<string,mixed>> $renglones
     * @return list<array{etiqueta:string, valor:string, destacado:bool}>
     */
    private function lineasTotales(array $header, array $renglones): array
    {
        $tipo = (int) ($header['tipo_comprobante'] ?? 0);
        $discriminaIva = $this->discriminaIva($tipo);
        $lineas = [];

        if ($discriminaIva) {
            $lineas[] = ['etiqueta' => 'Neto gravado', 'valor' => $this->importe($header['imp_neto'] ?? 0), 'destacado' => false];
            foreach ($this->ivaPorAlicuota($renglones) as $alicuota) {
                $lineas[] = [
                    'etiqueta' => 'IVA ' . $alicuota['porcentaje'] . ' %',
                    'valor' => $this->importe($alicuota['iva']),
                    'destacado' => false,
                ];
            }
        } else {
            $lineas[] = ['etiqueta' => 'Subtotal', 'valor' => $this->importe($header['imp_neto'] ?? 0), 'destacado' => false];
        }

        $lineas[] = ['etiqueta' => 'No gravado', 'valor' => $this->importe($header['imp_tot_conc'] ?? 0), 'destacado' => false];
        $lineas[] = ['etiqueta' => 'Exento', 'valor' => $this->importe($header['imp_op_ex'] ?? 0), 'destacado' => false];

        if ((float) ($header['imp_trib'] ?? 0) > 0) {
            $lineas[] = ['etiqueta' => 'Otros tributos', 'valor' => $this->importe($header['imp_trib']), 'destacado' => false];
        }

        $lineas[] = ['etiqueta' => 'Total', 'valor' => $this->importe($header['imp_total'] ?? 0), 'destacado' => true];

        return $lineas;
    }

    private function lineaTotal(FPDF $pdf, string $etiqueta, string $valor, bool $destacado = false): void
    {
        $x = 110;
        $y = $pdf->GetY();

        if ($destacado) {
            $pdf->SetFillColor(250, 244, 224);
            $pdf->SetDrawColor(214, 178, 66);
            $pdf->SetLineWidth(0.6);
            $pdf->Rect($x, $y, 90, 8, 'DF');
            $pdf->SetLineWidth(0.2);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->SetTextColor(20, 30, 45);
            $pdf->SetXY($x + 2, $y + 1.4);
            $pdf->Cell(53, 5, $pdf->encode($etiqueta), 0, 0, 'L');
            $pdf->Cell(33, 5, $pdf->encode($valor), 0, 0, 'R');
            $pdf->SetY($y + 8);
            $pdf->SetFont('Arial', '', 8);

            return;
        }

        $pdf->SetFillColor(241, 244, 248);
        $pdf->SetDrawColor(226, 231, 237);
        $pdf->Rect($x, $y, 55, 6, 'DF');
        $pdf->Rect($x + 55, $y, 35, 6, 'D');
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetXY($x + 2, $y + 1.2);
        $pdf->Cell(53, 4, $pdf->encode($etiqueta), 0, 0, 'L');
        $pdf->Cell(33, 4, $pdf->encode($valor), 0, 0, 'R');
        $pdf->SetY($y + 6);
        $pdf->SetFont('Arial', '', 8);
    }

    /** @param array<string,mixed> $header */
    private function pie(FPDF $pdf, array $header, string $qrPath, bool $numerarPaginas): void
    {
        $altoPagina = $pdf->GetPageHeight();
        $y = $altoPagina - 38;

        // El pie se reparte en dos columnas: QR/CAE a la izquierda y los
        // totales anclados a la derecha. La franja dorada queda sobre la
        // columna izquierda para no cruzar el bloque de totales.
        $pdf->SetFillColor(214, 178, 66);
        $pdf->Rect(10, $y, 95, 0.7, 'F');

        $pdf->Image($qrPath, 10, $y + 3, 26, 26, 'PNG');

        $pdf->SetTextColor(30, 40, 52);
        $pdf->SetFont('Arial', 'B', 8.5);
        $pdf->SetXY(41, $y + 7);
        $pdf->Cell(22, 4.5, $pdf->encode('C.A.E.'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->Cell(50, 4.5, $pdf->encode((string) ($header['cae'] ?? '')), 0, 0, 'L');

        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetXY(41, $y + 14);
        $pdf->Cell(22, 4.5, $pdf->encode('Vto. CAE:'), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8);
        $pdf->Cell(35, 4.5, $pdf->encode($this->fecha($header['cae_vencimiento'] ?? null)), 0, 0, 'L');

        $pdf->SetFont('Arial', '', 6.5);
        $pdf->SetTextColor(110, 120, 132);
        $pdf->SetXY(10, $altoPagina - 7);
        $pdf->Cell(130, 4, $pdf->encode('Comprobante generado por Vogel Consultoría - vogelconsultoria.com.ar'), 0, 0, 'L');
        if ($numerarPaginas) {
            $pdf->SetXY(140, $altoPagina - 7);
            $pdf->Cell(60, 4, $pdf->encode('Página ' . $pdf->PageNo() . ' de {nb}'), 0, 0, 'R');
        }
    }

    private function parEtiquetaValor(FPDF $pdf, float $x, float $y, float $anchoEtiqueta, string $etiqueta, string $valor): void
    {
        $pdf->SetFont('Arial', '', 7);
        $pdf->SetTextColor(110, 120, 132);
        $pdf->SetXY($x, $y + 1);
        $pdf->Cell($anchoEtiqueta, 4, $pdf->encode($etiqueta), 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8.5);
        $pdf->SetTextColor(20, 30, 45);
        $pdf->Cell(66 - $anchoEtiqueta, 4, $pdf->encode($valor), 0, 0, 'L');
    }

    private function asegurarEspacio(FPDF $pdf, float $alto): void
    {
        // Mismo margen inferior que SetAutoPageBreak() para no invadir el pie.
        if ($pdf->GetY() + $alto <= $pdf->GetPageHeight() - 44) {
            return;
        }

        $pdf->AddPage();
    }

    /** @param array<string,mixed> $header */
    private function periodoServicio(array $header): string
    {
        $desde = $this->fecha($header['fecha_servicio_desde'] ?? null);
        $hasta = $this->fecha($header['fecha_servicio_hasta'] ?? null);

        if ($desde === 'Sin dato' || $hasta === 'Sin dato') {
            return '';
        }

        return $desde . ' – ' . $hasta;
    }

    /**
     * @param list<array<string,mixed>> $renglones
     * @return list<array{porcentaje:string, iva:string}>
     */
    private function ivaPorAlicuota(array $renglones): array
    {
        $porAlicuota = [];
        foreach ($renglones as $renglon) {
            $porcentaje = (string) ($renglon['alicuota_porcentaje'] ?? '0.000');
            $base = (string) ($renglon['importe'] ?? '0.00');

            try {
                $baseEscalada = Decimal::parse($base, 2, 'importe del renglón');
                $ivaEscalado = Decimal::percentage($baseEscalada, 2, $porcentaje, 2);
            } catch (\Throwable) {
                continue;
            }

            $porAlicuota[$porcentaje] = ($porAlicuota[$porcentaje] ?? 0) + $ivaEscalado;
        }

        krsort($porAlicuota);

        $resultado = [];
        foreach ($porAlicuota as $porcentaje => $iva) {
            $resultado[] = [
                'porcentaje' => $this->porcentaje($porcentaje),
                'iva' => Decimal::format($iva, 2),
            ];
        }

        return $resultado;
    }

    /** @param array<string,mixed> $emisor */
    private function razonSocial(array $emisor): string
    {
        $razonSocial = trim((string) ($emisor['razon_social'] ?? ''));
        if ($razonSocial !== '') {
            return $razonSocial;
        }

        $fantasia = trim((string) ($emisor['nombre_fantasia'] ?? ''));

        return $fantasia !== '' ? $fantasia : 'Emisor sin datos fiscales';
    }

    /** @param array<string,mixed> $emisor */
    private function localidadProvincia(array $emisor): string
    {
        $partes = array_filter([
            trim((string) ($emisor['localidad'] ?? '')),
            trim((string) ($emisor['provincia'] ?? '')),
        ], static fn (string $parte): bool => $parte !== '');

        return $partes === [] ? 'Sin dato' : implode(', ', $partes);
    }

    /** @param array<string,mixed> $emisor */
    private function dato(array $emisor, string $campo): string
    {
        $valor = trim((string) ($emisor[$campo] ?? ''));

        return $valor === '' ? 'Sin dato' : $valor;
    }

    /** @param array<string,mixed> $header */
    private function numeroCompleto(array $header): string
    {
        $numero = $header['numero'] ?? null;
        if ($numero === null || (int) $numero <= 0) {
            return (string) ($header['numero_visible'] ?? 'Sin número');
        }

        return sprintf('%05d-%08d', (int) ($header['punto_venta'] ?? 0), (int) $numero);
    }

    private function nombreComprobante(string $tipoLabel): string
    {
        $nombre = preg_replace('/\s+[ABC]$/', '', $tipoLabel);

        return $nombre === null || trim($nombre) === '' ? 'Comprobante' : trim($nombre);
    }

    private function letra(int $tipo, string $tipoLabel): string
    {
        if (isset(self::LETRAS[$tipo])) {
            return self::LETRAS[$tipo];
        }

        if (preg_match('/([ABC])$/', trim($tipoLabel), $coincidencia) === 1) {
            return $coincidencia[1];
        }

        return 'C';
    }

    private function discriminaIva(int $tipo): bool
    {
        // Solo las facturas clase A discriminan IVA en el modelo del cliente.
        // B y C muestran subtotal, no gravado, exento y total, sin línea de
        // IVA.
        return in_array($tipo, [1, 2, 3], true);
    }

    private function fecha(mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            return 'Sin dato';
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? $value : date('d/m/Y', $timestamp);
    }

    private function importe(mixed $value): string
    {
        return number_format((float) $value, 2, ',', '.');
    }

    /** Cantidad sin ceros de más: 1 en vez de 1,0000. */
    private function cantidad(mixed $value, int $decimales = 4): string
    {
        $texto = number_format((float) $value, $decimales, ',', '.');
        if (str_contains($texto, ',')) {
            $texto = rtrim(rtrim($texto, '0'), ',');
        }

        return $texto === '' ? '0' : $texto;
    }

    private function porcentaje(mixed $value): string
    {
        return $this->cantidad($value, 2);
    }

    private function cotizacion(mixed $value): string
    {
        return number_format((float) $value, 4, ',', '.');
    }
}
