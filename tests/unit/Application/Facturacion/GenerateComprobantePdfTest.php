<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteFilters;
use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\FacturacionConnection;
use App\Application\Facturacion\GenerateComprobantePdf;
use App\Application\Facturacion\Port\ComprobantePdfRenderer;
use App\Application\Facturacion\Port\ComprobanteReadModel;
use App\Application\Identity\ActorContext;
use PHPUnit\Framework\TestCase;
use Tests\Support\Facturacion\InMemoryEmisorFiscalReader;
use Tests\Support\Facturacion\InMemoryFacturacionConnectionStore;

/**
 * Reimpresión: solo autorizados con número y CAE; snapshot fiscal congelado y
 * respaldo actual cuando el comprobante no lo tiene. Sin CUIT de certificado
 * no hay QR posible y el error le dice al operador dónde configurarlo.
 */
final class GenerateComprobantePdfTest extends TestCase
{
    public function testImprimeUnComprobanteAutorizadoConSuSnapshot(): void
    {
        $renderer = new ComprobantePdfRendererFake();
        $caso = $this->caso($this->fichaConSnapshot(), renderer: $renderer);

        $pdf = $caso->execute($this->actor(), 2);

        self::assertSame('%PDF-1.4 comprobante', $pdf['content']);
        self::assertSame('comprobante-11-0001-00000104.pdf', $pdf['filename']);
        self::assertSame('PAWLUK DUBLIN, MARIELA ELISA', $renderer->recibido['emisor']['razon_social']);
        self::assertSame('23280597864', $renderer->recibido['emisor']['cuit']);
        self::assertTrue($renderer->recibido['homologacion']);
        self::assertSame([], $renderer->recibido['faltantes']);
        self::assertStringStartsWith('https://www.afip.gob.ar/fe/qr/?p=', $renderer->recibido['qr_url']);

        $json = base64_decode(urldecode(substr($renderer->recibido['qr_url'], strlen('https://www.afip.gob.ar/fe/qr/?p='))), true);
        $qr = json_decode((string) $json, true);
        self::assertSame(20233472035, $qr['cuit']);
        self::assertSame(86501158195563, $qr['codAut']);
        self::assertSame(104, $qr['nroCmp']);
        self::assertSame(200, $qr['importe']);
    }

    public function testFacturaEUsaElQrConTipo19MonedaDolYFallbackSinDocumento(): void
    {
        $ficha = $this->fichaConSnapshot([
            'tipo_comprobante' => 19,
            'tipo_label' => 'Factura E',
            'moneda' => 'DOL',
            'cotizacion' => '1191.7390',
            'imp_neto' => '90.00',
            'imp_iva' => '0.00',
            'imp_total' => '90.00',
            'cliente' => [
                'tipo_documento' => null,
                'documento' => null,
                'condicion_iva_id' => 9,
                'condicion_iva_label' => 'Cliente del Exterior',
            ],
            'exportacion' => [
                'tipo_expo' => 1,
                'tipo_expo_label' => 'Bienes',
                'dst_cmp' => 200,
                'dst_cmp_nombre' => 'Paraguay',
                'domicilio_cliente' => 'Asunción',
                'forma_pago' => '1',
                'incoterms' => 'FOB',
                'incoterms_ds' => null,
                'idioma_cbte' => 1,
                'idioma_label' => 'Español',
                'fecha_pago' => null,
                'permiso_existente' => 'N',
            ],
            'renglones' => [[
                'id' => 1,
                'secuencia' => 1,
                'descripcion' => 'Servicio exportado',
                'cantidad' => '1.0000',
                'precio_unitario' => '90.0000',
                'importe' => '90.00',
                'alicuota_iva_id' => null,
                'alicuota_nombre' => null,
                'alicuota_porcentaje' => '0.000',
                'umed' => 1,
                'codigo_exportacion' => 'COD-1',
                'bonificacion' => '0.00',
            ]],
        ]);
        $renderer = new ComprobantePdfRendererFake();
        $caso = $this->caso($ficha, renderer: $renderer);

        $caso->execute($this->actor(), 2);

        $json = base64_decode(urldecode(substr($renderer->recibido['qr_url'], strlen('https://www.afip.gob.ar/fe/qr/?p='))), true);
        $qr = json_decode((string) $json, true);
        self::assertSame(19, $qr['tipoCmp']);
        self::assertSame('DOL', $qr['moneda']);
        self::assertSame(99, $qr['tipoDocRec']);
        self::assertSame(0, $qr['nroDocRec']);
        self::assertSame('Factura E', $renderer->recibido['comprobante']['tipo_label']);
        self::assertSame('Bienes', $renderer->recibido['comprobante']['exportacion']['tipo_expo_label']);
    }

    public function testNoImprimeUnComprobantePendienteORechazado(): void
    {
        foreach (['PENDIENTE', 'RECHAZADO', 'BORRADOR', 'ERROR'] as $estado) {
            $ficha = $this->fichaConSnapshot(['estado' => $estado, 'cae' => null, 'numero' => null, 'numero_visible' => 'Borrador']);
            $renderer = new ComprobantePdfRendererFake();
            $caso = $this->caso($ficha, renderer: $renderer);

            try {
                $caso->execute($this->actor(), 2);
                self::fail('Un comprobante ' . $estado . ' no se reimprime.');
            } catch (DomainException $exception) {
                self::assertStringContainsString('autorizado', $exception->getMessage());
                self::assertSame([], $renderer->recibido);
            }
        }
    }

    public function testNoImprimeUnComprobanteDeOtraEmpresa(): void
    {
        $caso = $this->caso(null);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no existe o no pertenece');

        $caso->execute($this->actor(), 2);
    }

    public function testSinSnapshotUsaElEmisorYLaConexionActuales(): void
    {
        $ficha = $this->fichaConSnapshot([
            'emisor' => [
                'cuit' => null, 'razon_social' => null, 'domicilio' => null,
                'condicion_iva_id' => null, 'ingresos_brutos' => null,
                'inicio_actividades' => null, 'cuit_certificado' => null,
            ],
        ]);
        $renderer = new ComprobantePdfRendererFake();
        $caso = $this->caso(
            $ficha,
            renderer: $renderer,
            emisorActual: new EmisorFiscal(
                '23280597864',
                'PAWLUK DUBLIN, MARIELA ELISA',
                'TSA',
                'Concepción del Uruguay 2064',
                'Oberá',
                'Misiones',
                '3360',
                1,
                '9146718849',
                '2009-07-01',
            ),
            cuitCertificado: '20233472035',
        );

        $caso->execute($this->actor(), 2);

        self::assertSame('23280597864', $renderer->recibido['emisor']['cuit']);
        self::assertSame('20233472035', $renderer->recibido['emisor']['cuit_certificado']);
        self::assertTrue($renderer->recibido['homologacion']);
        self::assertSame([], $renderer->recibido['faltantes']);
    }

    public function testSinCuitDelCertificadoElErrorExplicaConfigurarLaConexion(): void
    {
        $ficha = $this->fichaConSnapshot([
            'emisor' => [
                'cuit' => '23280597864', 'razon_social' => 'TSA', 'domicilio' => 'Oberá',
                'condicion_iva_id' => 1, 'ingresos_brutos' => null,
                'inicio_actividades' => null, 'cuit_certificado' => null,
            ],
        ]);

        $caso = $this->caso($ficha, sinConexion: true);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('conexión de facturación');

        $caso->execute($this->actor(), 2);
    }

    public function testSinDatosDelEmisorElPdfExplicaQueFalta(): void
    {
        $ficha = $this->fichaConSnapshot([
            'emisor' => [
                'cuit' => null, 'razon_social' => null, 'domicilio' => null,
                'condicion_iva_id' => null, 'ingresos_brutos' => null,
                'inicio_actividades' => null, 'cuit_certificado' => null,
            ],
        ]);
        $renderer = new ComprobantePdfRendererFake();
        $caso = $this->caso($ficha, renderer: $renderer, cuitCertificado: '20233472035');

        $pdf = $caso->execute($this->actor(), 2);

        self::assertSame('%PDF-1.4 comprobante', $pdf['content']);
        self::assertSame(['CUIT', 'razón social', 'domicilio fiscal', 'condición de IVA'], $renderer->recibido['faltantes']);
    }

    public function testSinPermisoDeImpresionNoSeGeneraNada(): void
    {
        $renderer = new ComprobantePdfRendererFake();
        $caso = $this->caso($this->fichaConSnapshot(), renderer: $renderer);
        $actor = new ActorContext(1, 4, false, true, ['Consulta'], ['facturacion.ver'], []);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('permiso para imprimir');

        $caso->execute($actor, 2);
    }

    /**
     * @param array<string,mixed>|null $ficha
     */
    private function caso(
        ?array $ficha,
        ?ComprobantePdfRendererFake $renderer = null,
        ?EmisorFiscal $emisorActual = null,
        ?string $cuitCertificado = null,
        bool $sinConexion = false,
    ): GenerateComprobantePdf {
        $emisores = new InMemoryEmisorFiscalReader();
        if ($emisorActual !== null) {
            $emisores->registrar(4, $emisorActual);
        }

        $conexiones = new InMemoryFacturacionConnectionStore();
        if (! $sinConexion && $cuitCertificado !== null) {
            $conexiones->registrar(4, new FacturacionConnection(
                'https://portal.example.test',
                'homologacion',
                'clave-de-prueba',
                60,
                $cuitCertificado,
            ));
        }

        return new GenerateComprobantePdf(
            new ComprobanteReadModelFake($ficha),
            $renderer ?? new ComprobantePdfRendererFake(),
            $emisores,
            $conexiones,
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 4, false, true, ['Administrador'], ['facturacion.imprimir'], []);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private function fichaConSnapshot(array $overrides = []): array
    {
        $ficha = [
            'id' => 2,
            'empresa' => ['id' => 4, 'nombre' => 'TSA'],
            'cliente' => [
                'id' => 10,
                'nombre' => 'Acme S.A.',
                'documento' => '30-71234567-8',
                'tipo_documento' => 80,
                'tipo_documento_label' => 'CUIT',
                'condicion_iva_id' => 1,
                'condicion_iva_label' => 'Responsable Inscripto',
            ],
            'tipo_comprobante' => 11,
            'tipo_label' => 'Factura C',
            'punto_venta' => 1,
            'numero' => 104,
            'numero_visible' => '00000104',
            'fecha' => '2026-12-11',
            'concepto' => 1,
            'concepto_label' => 'Productos',
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'imp_neto' => '200.00',
            'imp_iva' => '0.00',
            'imp_total' => '200.00',
            'imp_trib' => '0.00',
            'imp_tot_conc' => '0.00',
            'imp_op_ex' => '0.00',
            'estado' => 'AUTORIZADO',
            'estado_label' => 'Autorizado',
            'cae' => '86501158195563',
            'cae_vencimiento' => '2026-12-21',
            'observaciones' => null,
            'referencia_externa' => 'fact-2',
            'codigo_resultado' => null,
            'emisor' => [
                'cuit' => '23280597864',
                'razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
                'domicilio' => 'Concepción del Uruguay 2064',
                'condicion_iva_id' => 1,
                'ingresos_brutos' => '9146718849',
                'inicio_actividades' => '2009-07-01',
                'cuit_certificado' => '20233472035',
            ],
            'renglones' => [[
                'id' => 1,
                'secuencia' => 1,
                'descripcion' => 'Servicio de transporte',
                'cantidad' => '2.0000',
                'precio_unitario' => '100.0000',
                'importe' => '200.00',
                'alicuota_iva_id' => 1,
                'alicuota_nombre' => 'IVA 0%',
                'alicuota_porcentaje' => '0.000',
            ]],
            'historial' => [],
        ];

        return array_replace_recursive($ficha, $overrides);
    }
}

/** @internal */
final class ComprobantePdfRendererFake implements ComprobantePdfRenderer
{
    /** @var array<string,mixed> */
    public array $recibido = [];

    public function render(array $comprobante): string
    {
        $this->recibido = $comprobante;

        return '%PDF-1.4 comprobante';
    }
}

/** @internal */
final class ComprobanteReadModelFake implements ComprobanteReadModel
{
    /** @param array<string,mixed>|null $ficha */
    public function __construct(private readonly ?array $ficha)
    {
    }

    public function list(int $companyId, ComprobanteFilters $filters): array
    {
        return ['rows' => [], 'pagination' => ['page' => 1, 'perPage' => 25, 'total' => 0, 'totalPages' => 1]];
    }

    public function find(int $companyId, int $comprobanteId): ?array
    {
        return $companyId === 4 && $this->ficha !== null ? $this->ficha : null;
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
        return [];
    }

    public function alicuota(int $companyId, int $alicuotaId): ?array
    {
        return null;
    }
}
