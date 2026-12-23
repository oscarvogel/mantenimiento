<?php

declare(strict_types=1);

use App\Application\Facturacion\QrFiscal;
use App\Infrastructure\Facturacion\FpdfComprobantePdfGenerator;
use PHPUnit\Framework\TestCase;

/**
 * El PDF sigue el modelo de factura del cliente: letra con su código ARCA,
 * encabezados de renglón visibles y totales según la clase del comprobante.
 * Una Factura C no discrimina IVA; una A lo desglosa por alícuota.
 *
 * El texto se compara después de convertir de windows-1252 a UTF-8. Para
 * "en el bloque de totales" se recorta el texto desde "Subtotal": el
 * encabezado del receptor sí menciona la condición frente al IVA.
 */
final class FpdfComprobantePdfGeneratorTest extends TestCase
{
    public function testGeneraUnPdfConElModeloYLaFacturaCSinDiscriminarIva(): void
    {
        $pdf = (new FpdfComprobantePdfGenerator())->render($this->datos());
        $texto = $this->texto($pdf);

        self::assertStringStartsWith('%PDF', $pdf);
        self::assertGreaterThan(1000, strlen($pdf));

        // Encabezado del modelo.
        self::assertStringContainsString('PAWLUK DUBLIN, MARIELA ELISA', $texto);
        self::assertStringContainsString('23280597864', $texto);
        self::assertStringContainsString('COD.11', $texto);
        self::assertStringContainsString('Original', $texto);
        self::assertStringContainsString('Nro: 00001-00000105', $texto);
        self::assertStringContainsString('HOMOLOGACIÓN', $texto);

        // Bloque del cliente con domicilio del padrón.
        self::assertStringContainsString('Acme S.A.', $texto);
        self::assertStringContainsString('Dirección:', $texto);
        self::assertStringContainsString('Av. Siempre Viva 742', $texto);
        self::assertStringContainsString('Localidad:', $texto);
        self::assertStringContainsString('Posadas', $texto);
        self::assertStringContainsString('Provincia:', $texto);

        // Renglones con encabezados visibles y dos decimales argentinos.
        self::assertStringContainsString('Descripción', $texto);
        self::assertStringContainsString('Cantidad', $texto);
        self::assertStringContainsString('Precio', $texto);
        self::assertStringContainsString('Importe', $texto);
        self::assertStringContainsString('200,00', $texto);

        // La letra C grande del recuadro.
        self::assertStringContainsString('(C) Tj', $pdf);

        // Totales: una Factura C no muestra IVA ni neto gravado.
        $totales = $this->bloqueTotales($texto);
        self::assertStringContainsString('Subtotal', $totales);
        self::assertStringContainsString('No gravado', $totales);
        self::assertStringContainsString('Exento', $totales);
        self::assertStringContainsString('Total', $totales);
        self::assertStringNotContainsString('IVA', $totales);
        self::assertStringNotContainsString('Neto gravado', $totales);
        self::assertStringContainsString('Pesos', $totales, 'La moneda se muestra con su nombre, no con el código.');
    }

    public function testFacturaADiscriminaElIvaPorAlicuota(): void
    {
        $datos = $this->datos([
            'tipo_comprobante' => 1,
            'tipo_label' => 'Factura A',
            'imp_neto' => '1000.00',
            'imp_iva' => '210.00',
            'imp_total' => '1210.00',
            'renglones' => [[
                'secuencia' => 1,
                'descripcion' => 'Servicio profesional',
                'cantidad' => '1.0000',
                'precio_unitario' => '1000.0000',
                'alicuota_porcentaje' => '21.000',
                'importe' => '1000.00',
            ]],
        ]);
        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($datos));

        self::assertStringContainsString('COD.01', $texto);
        self::assertStringContainsString('(A) Tj', $texto);

        $totales = $this->bloqueTotales($texto, 'Neto gravado');
        self::assertStringContainsString('Neto gravado', $totales);
        self::assertStringContainsString('IVA 21 %', $totales);
        self::assertStringContainsString('210,00', $totales);
        self::assertStringContainsString('Total', $totales);
    }

    public function testLaDivisoriaDelEncabezadoQuedaDebajoDelUltimoTexto(): void
    {
        foreach ([false, true] as $homologacion) {
            $datos = $this->datos();
            $datos['homologacion'] = $homologacion;
            $stream = $this->contenido((new FpdfComprobantePdfGenerator())->render($datos));

            self::assertSame(
                1,
                preg_match('/BT\s+([\d.]+)\s+([\d.]+)\s+Td\s+\(Inicio actividades:[^)]*\)\s+Tj/', $stream, $coincidencia),
                'El encabezado debe imprimir Inicio actividades con coordenadas propias.',
            );
            $textoY = (float) $coincidencia[2];

            $lineaY = null;
            foreach ($this->lineasHorizontales($stream) as $linea) {
                if (abs($linea[2] - $linea[0]) > 500) {
                    $lineaY = $linea[1];
                    break;
                }
            }

            self::assertNotNull($lineaY, 'El encabezado debe tener su línea divisoria.');
            self::assertLessThan(
                $textoY,
                $lineaY,
                'La línea divisoria no puede pasar por encima de "Inicio actividades" (homologación: '
                    . ($homologacion ? 'sí' : 'no') . ').',
            );
        }
    }

    public function testPrecioEImporteLlevanDosDecimalesArgentinosYCantidadSinCerosDeMas(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['renglones'][0]['precio_unitario'] = '1500.0000';
        $datos['comprobante']['renglones'][0]['importe'] = '1234.56';
        $datos['comprobante']['imp_neto'] = '1234.56';
        $datos['comprobante']['imp_total'] = '1234.56';

        $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
        $texto = $this->texto($pdf);

        self::assertStringContainsString('1.500,00', $texto, 'El precio siempre lleva dos decimales.');
        self::assertStringContainsString('1.234,56', $texto);
        self::assertStringContainsString('(1) Tj', $pdf, 'La cantidad no lleva ceros de más.');
        self::assertStringNotContainsString('1,0000', $texto);
        self::assertStringNotContainsString('(1500.00) Tj', $pdf);
    }

    public function testElSeparadorDeRenglonesCruzaTodoElAnchoAunqueLaDescripcionSeaMultilinea(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['renglones'] = [
            [
                'secuencia' => 1,
                'descripcion' => 'Honorarios profesionales desarrollo y mantenimiento de sistemas informáticos con una descripción suficientemente larga para ocupar dos líneas',
                'cantidad' => '1.0000',
                'precio_unitario' => '1500.0000',
                'alicuota_porcentaje' => '0.000',
                'importe' => '1500.00',
            ],
            [
                'secuencia' => 2,
                'descripcion' => 'Segundo renglón corto',
                'cantidad' => '1.0000',
                'precio_unitario' => '500.0000',
                'alicuota_porcentaje' => '0.000',
                'importe' => '500.00',
            ],
        ];

        $stream = $this->contenido((new FpdfComprobantePdfGenerator())->render($datos));
        $separadores = array_values(array_filter(
            $this->lineasHorizontales($stream),
            static fn (array $linea): bool => abs($linea[2] - $linea[0]) > 100,
        ));

        // División del encabezado + un separador por cada renglón.
        self::assertGreaterThanOrEqual(3, count($separadores));

        foreach (array_slice($separadores, 1) as $separador) {
            self::assertGreaterThan(
                530,
                abs($separador[2] - $separador[0]),
                'Cada renglón tiene un único separador que cruza todo el ancho de la tabla.',
            );
        }
    }

    public function testFacturaBTampocoDiscriminaIva(): void
    {
        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($this->datos([
            'tipo_comprobante' => 6,
            'tipo_label' => 'Factura B',
            'imp_neto' => '121.00',
            'imp_iva' => '21.00',
            'imp_total' => '121.00',
        ])));

        self::assertStringContainsString('COD.06', $texto);
        self::assertStringContainsString('(B) Tj', $texto);
        $totales = $this->bloqueTotales($texto);
        self::assertStringNotContainsString('IVA', $totales);
        self::assertStringNotContainsString('Neto gravado', $totales);
    }

    public function testUnConceptoServicioMuestraElPeriodoYElVencimientoDePago(): void
    {
        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($this->datos([
            'concepto' => 2,
            'concepto_label' => 'Servicios',
            'fecha_servicio_desde' => '2026-12-01',
            'fecha_servicio_hasta' => '2026-12-31',
            'fecha_vencimiento_pago' => '2027-01-15',
        ])));

        self::assertStringContainsString('Período facturado:', $texto);
        self::assertStringContainsString('01/12/2026 – 31/12/2026', $texto);
        self::assertStringContainsString('Vencimiento de pago:', $texto);
        self::assertStringContainsString('15/01/2027', $texto);
    }

    public function testUnComprobanteServicioAnteriorSinFechasNoMuestraPeriodoYNoFalla(): void
    {
        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($this->datos([
            'concepto' => 2,
            'concepto_label' => 'Servicios',
            'fecha_servicio_desde' => null,
            'fecha_servicio_hasta' => null,
            'fecha_vencimiento_pago' => null,
        ])));

        self::assertStringNotContainsString('Período facturado:', $texto);
        self::assertStringNotContainsString('Vencimiento de pago:', $texto);
    }

    public function testUnClienteSinDireccionOmiteLasFilasDelDomicilio(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['cliente']['direccion'] = null;
        $datos['comprobante']['cliente']['localidad'] = null;
        $datos['comprobante']['cliente']['provincia'] = null;

        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($datos));

        self::assertStringNotContainsString('Dirección:', $texto);
        self::assertStringNotContainsString('Localidad:', $texto);
        self::assertStringNotContainsString('Provincia:', $texto);
        self::assertStringNotContainsString('null', $texto);
    }

    public function testLosTotalesQuedanAncladosAlPieEnLaUltimaPagina(): void
    {
        $casos = [
            'Factura C con un renglón' => [
                'tipo_comprobante' => 11,
                'tipo_label' => 'Factura C',
                'renglones' => 1,
                'paginas_minimas' => 1,
            ],
            'Factura C multipágina' => [
                'tipo_comprobante' => 11,
                'tipo_label' => 'Factura C',
                'renglones' => 80,
                'paginas_minimas' => 2,
            ],
            'Factura A con IVA' => [
                'tipo_comprobante' => 1,
                'tipo_label' => 'Factura A',
                'renglones' => 1,
                'paginas_minimas' => 1,
            ],
        ];

        foreach ($casos as $nombre => $caso) {
            $renglones = [];
            for ($i = 1; $i <= $caso['renglones']; $i++) {
                $renglones[] = [
                    'secuencia' => $i,
                    'descripcion' => 'Servicio profesional ' . $i,
                    'cantidad' => '1.0000',
                    'precio_unitario' => '1000.0000',
                    'alicuota_porcentaje' => $caso['tipo_comprobante'] === 1 ? '21.000' : '0.000',
                    'importe' => '1000.00',
                ];
            }

            $datos = $this->datos([
                'tipo_comprobante' => $caso['tipo_comprobante'],
                'tipo_label' => $caso['tipo_label'],
                'imp_neto' => $caso['tipo_comprobante'] === 1 ? (string) (1000 * $caso['renglones']) : '200.00',
                'imp_iva' => $caso['tipo_comprobante'] === 1 ? (string) (210 * $caso['renglones']) : '0.00',
                'imp_total' => $caso['tipo_comprobante'] === 1 ? (string) (1210 * $caso['renglones']) : '200.00',
                'renglones' => $renglones,
            ]);
            $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
            $stream = $this->contenido($pdf);

            preg_match_all('~\/Type\s*\/Page\b~', $pdf, $paginas);
            self::assertGreaterThanOrEqual(
                $caso['paginas_minimas'],
                count($paginas[0]),
                $nombre . ': cantidad de páginas inesperada.',
            );

            $totalY = $this->coordenadaYTexto($stream, 'Total');
            self::assertLessThan(
                300.0,
                $totalY,
                $nombre . ': el texto "Total" debe quedar en el tercio inferior de la página (coordenada Y PDF < 300 pt).',
            );

            // Los totales se dibujan una sola vez: nunca en páginas anteriores.
            self::assertSame(
                1,
                preg_match_all('/BT\s+[\d.]+\s+[\d.]+\s+Td\s+\(Total\)\s+Tj/', $stream),
                $nombre . ': los totales solo se dibujan en la última página.',
            );

            if ($caso['tipo_comprobante'] === 1) {
                $ivaY = $this->coordenadaYTexto($stream, 'IVA 21 %');
                self::assertLessThan(300.0, $ivaY, $nombre . ': el IVA también integra el bloque anclado.');
            }
        }
    }

    public function testLaGeneracionNoImprimeAvisosFueraDelContenidoPdf(): void
    {
        $nivel = error_reporting(E_ALL);
        $displayErrors = ini_set('display_errors', '1');
        $salida = '';
        $pdf = '';

        ob_start();
        try {
            $pdf = (new FpdfComprobantePdfGenerator())->render($this->datos());
            $salida = ob_get_contents();
        } finally {
            ob_end_clean();
            error_reporting($nivel);
            if ($displayErrors !== false) {
                ini_set('display_errors', $displayErrors);
            }
        }

        self::assertSame('', $salida, 'No debe imprimirse ningún aviso antes del PDF.');
        self::assertStringStartsWith('%PDF', $pdf);
    }

    public function testSinQrNoGeneraUnPdfIncompleto(): void
    {
        $datos = $this->datos();
        $datos['qr_url'] = '';

        $this->expectException(RuntimeException::class);

        (new FpdfComprobantePdfGenerator())->render($datos);
    }

    public function testLaDescripcionConFormatoSeImprimeSinEtiquetasHtml(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['renglones'][0]['descripcion'] =
            '<strong>Negrita</strong> <em>cursiva</em> <u>sub</u> <span style="font-size:24px">grande</span><br>segunda línea';

        $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
        $texto = $this->texto($pdf);

        self::assertStringContainsString('Negrita', $texto);
        self::assertStringContainsString('cursiva', $texto);
        self::assertStringContainsString('sub', $texto);
        self::assertStringContainsString('grande', $texto);
        self::assertStringContainsString('segunda línea', $texto);
        self::assertStringNotContainsString('<strong>', $texto);
        self::assertStringNotContainsString('<span', $texto);
    }

    public function testLaDescripcionConScriptSeImprimeSinElContenidoDelScript(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['renglones'][0]['descripcion'] = '<script>alert(1)</script>Hola';

        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($datos));

        self::assertStringContainsString('Hola', $texto);
        self::assertStringNotContainsString('alert(1)', $texto);
    }

    public function testUnRenglonMuyLargoSeImprimeEnVariasPaginasRepitiendoElEncabezadoDeTabla(): void
    {
        $datos = $this->datos();
        $datos['comprobante']['renglones'][0]['descripcion'] = str_repeat('palabra ', 560);

        $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
        $texto = $this->texto($pdf);

        preg_match_all('~\/Type\s*\/Page\b~', $pdf, $paginas);
        self::assertGreaterThanOrEqual(2, count($paginas[0]), 'El renglón largo debe ocupar más de una página.');

        self::assertGreaterThanOrEqual(
            2,
            substr_count($texto, 'Descripción'),
            'El encabezado de tabla se repite en cada página que continúa el renglón.',
        );
    }

    public function testConDescripcionEnriquecidaLosTotalesSiguenUnaSolaVezYLaCotizacionSeMuestra(): void
    {
        $datos = $this->datos([
            'moneda' => 'DOL',
            'cotizacion' => '1180.5000',
        ]);
        $datos['comprobante']['renglones'][0]['descripcion'] = '<strong>Servicio</strong> en dólares';

        $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
        $texto = $this->texto($pdf);
        $stream = $this->contenido($pdf);

        self::assertSame(
            1,
            preg_match_all('/BT\s+[\d.]+\s+[\d.]+\s+Td\s+\(Total\)\s+Tj/', $stream),
            'Los totales se dibujan una sola vez, al final.',
        );
        self::assertStringContainsString('Cotización:', $texto);
        self::assertStringContainsString('1.180,5000', $texto);
    }

    public function testLasObservacionesEnriquecidasAparecenEnElPdf(): void
    {
        $datos = $this->datos([
            'observaciones' => '<strong>Nota</strong> <em>importante</em><br>segunda línea de observaciones',
        ]);

        $texto = $this->texto((new FpdfComprobantePdfGenerator())->render($datos));

        self::assertStringContainsString('Observaciones:', $texto);
        self::assertStringContainsString('Nota', $texto);
        self::assertStringContainsString('importante', $texto);
        self::assertStringContainsString('segunda línea de observaciones', $texto);
        self::assertStringNotContainsString('<strong>', $texto);
    }

    public function testFacturaEGeneraPdfConExportacionDestinoIncotermsYSinColumnaDeIva(): void
    {
        $datos = $this->datos([
            'tipo_comprobante' => 19,
            'tipo_label' => 'Factura E',
            'moneda' => 'DOL',
            'cotizacion' => '1191.7390',
            'imp_neto' => '90.00',
            'imp_iva' => '0.00',
            'imp_total' => '90.00',
            'cliente' => [
                'id' => 17,
                'nombre' => 'Exportadora Sur SRL',
                'tipo_documento_label' => 'Otro',
                'documento' => '123456789',
                'condicion_iva_label' => 'Cliente del Exterior',
                'direccion' => null,
                'localidad' => null,
                'provincia' => null,
            ],
            'exportacion' => [
                'tipo_expo' => 1,
                'tipo_expo_label' => 'Bienes',
                'dst_cmp' => 200,
                'dst_cmp_nombre' => 'Paraguay',
                'domicilio_cliente' => 'Avda. Mariscal López 1234',
                'cuit_pais_cliente' => '800123456',
                'id_impositivo' => 'PY-800123456',
                'forma_pago' => '1',
                'incoterms' => 'FOB',
                'incoterms_ds' => 'Puerto de Asunción',
                'idioma_cbte' => 1,
                'idioma_label' => 'Español',
                'fecha_pago' => null,
                'permiso_existente' => 'N',
            ],
            'renglones' => [[
                'secuencia' => 1,
                'descripcion' => 'Producto de exportación',
                'cantidad' => '1.0000',
                'precio_unitario' => '100.0000',
                'alicuota_porcentaje' => '0.000',
                'importe' => '90.00',
                'umed' => 1,
                'codigo_exportacion' => 'COD-1',
                'bonificacion' => '10.00',
            ]],
        ]);

        $pdf = (new FpdfComprobantePdfGenerator())->render($datos);
        $texto = $this->texto($pdf);

        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('COD.19', $texto);
        self::assertStringContainsString('Factura E', $texto);
        self::assertStringContainsString('(E) Tj', $pdf);
        self::assertStringContainsString('Exportación', $texto);
        self::assertStringContainsString('País destino:', $texto);
        self::assertStringContainsString('Paraguay', $texto);
        self::assertStringContainsString('código 200', $texto);
        self::assertStringContainsString('Avda. Mariscal López 1234', $texto);
        self::assertStringContainsString('800123456', $texto);
        self::assertStringContainsString('PY-800123456', $texto);
        self::assertStringContainsString('Cliente del Exterior', $texto);
        self::assertStringContainsString('Incoterms:', $texto);
        self::assertStringContainsString('FOB - Puerto de Asunción', $texto);
        self::assertStringContainsString('Español', $texto);
        self::assertStringContainsString('UM', $texto);
        self::assertStringContainsString('Bonif.', $texto);
        self::assertStringContainsString('COD-1', $texto);
        self::assertStringContainsString('10,00', $texto);

        $totales = $this->bloqueTotales($texto);
        self::assertStringNotContainsString('IVA 21', $totales);
        self::assertStringContainsString('Dólares', $totales);
    }

    private function texto(string $pdf): string
    {
        $texto = iconv('windows-1252', 'UTF-8//IGNORE', $pdf);

        self::assertIsString($texto, 'El PDF debe poder leerse como texto windows-1252.');

        return $texto;
    }

    /**
     * Contenido dibujado del PDF (sin compresión): permite verificar
     * coordenadas reales de textos y líneas.
     */
    private function contenido(string $pdf): string
    {
        preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $pdf, $streams);

        return implode("\n", $streams[1]);
    }

    private function coordenadaYTexto(string $stream, string $texto): float
    {
        $patron = '/BT\s+([\d.]+)\s+([\d.]+)\s+Td\s+\(' . preg_quote($texto, '/') . '\)\s+Tj/';
        self::assertSame(
            1,
            preg_match($patron, $stream, $coincidencia),
            'No se encontró una única coordenada para "' . $texto . '".',
        );

        return (float) $coincidencia[2];
    }

    /** @return list<array{0:float,1:float,2:float,3:float}> [x1, y1, x2, y2] */
    private function lineasHorizontales(string $stream): array
    {
        preg_match_all('/([\d.]+) ([\d.]+) m ([\d.]+) ([\d.]+) l S/', $stream, $coincidencias, PREG_SET_ORDER);

        $lineas = [];
        foreach ($coincidencias as $coincidencia) {
            $x1 = (float) $coincidencia[1];
            $y1 = (float) $coincidencia[2];
            $x2 = (float) $coincidencia[3];
            $y2 = (float) $coincidencia[4];

            if (abs($y1 - $y2) < 0.01) {
                $lineas[] = [$x1, $y1, $x2, $y2];
            }
        }

        return $lineas;
    }

    private function bloqueTotales(string $texto, string $inicio = 'Subtotal'): string
    {
        $posicion = strpos($texto, $inicio);
        self::assertNotFalse($posicion, 'El bloque de totales debe empezar con ' . $inicio . '.');

        return substr($texto, $posicion);
    }

    /** @param array<string,mixed> $headerOverrides @return array<string,mixed> */
    private function datos(array $headerOverrides = []): array
    {
        $header = [
            'tipo_comprobante' => 11,
            'tipo_label' => 'Factura C',
            'punto_venta' => 1,
            'numero' => 105,
            'numero_visible' => '00000105',
            'fecha' => '2026-12-11',
            'concepto' => 1,
            'concepto_label' => 'Productos',
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'cae' => '86501158195563',
            'cae_vencimiento' => '2026-12-21',
            'fecha_servicio_desde' => null,
            'fecha_servicio_hasta' => null,
            'fecha_vencimiento_pago' => null,
            'cliente' => [
                'id' => 17,
                'nombre' => 'Acme S.A.',
                'tipo_documento_label' => 'CUIT',
                'documento' => '30712345678',
                'condicion_iva_label' => 'Responsable Inscripto',
                'direccion' => 'Av. Siempre Viva 742',
                'localidad' => 'Posadas',
                'provincia' => 'Misiones',
            ],
            'renglones' => [[
                'secuencia' => 1,
                'descripcion' => 'Honorarios profesionales desarrollo y mantenimiento de sistemas informáticos',
                'cantidad' => '1.0000',
                'precio_unitario' => '200.0000',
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
        ];

        return [
            'comprobante' => array_replace($header, $headerOverrides),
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
                'cuit_certificado' => '20334720350',
            ],
            'qr_url' => QrFiscal::url([
                'fecha' => '2026-12-11',
                'cuit' => '20334720350',
                'punto_venta' => 1,
                'tipo_comprobante' => 11,
                'numero' => 105,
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
