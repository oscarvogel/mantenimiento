<?php

declare(strict_types=1);

use App\Application\Facturacion\ComprobanteFilters;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Read model de Facturación contra SQLite.
 *
 * El esquema replica el tipo real de las migraciones: `estado` es VARCHAR y
 * los importes son DECIMAL, no FLOAT. Un tipo divergente haría pasar el test
 * en SQLite y devolver cero filas en MySQL.
 *
 * La regla que se prueba es el aislamiento por empresa y que los filtros no
 * amplíen el resultado: listado, ficha y autocomplete nunca ven otra empresa.
 */
final class CodeIgniterComprobanteReadModelTest extends TestCase
{
    private BaseConnection $database;
    private CodeIgniterComprobanteReadModel $model;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El read model de facturación requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->buildSchema();
        $this->seed();

        $this->model = new CodeIgniterComprobanteReadModel($this->database);
    }

    public function testListadoSoloDevuelveLaEmpresaDelActor(): void
    {
        $page = $this->model->list(1, new ComprobanteFilters());

        self::assertSame(3, $page['pagination']['total']);
        self::assertSame([100, 101, 102], array_column($page['rows'], 'id'));
        self::assertSame('Acme S.A.', $page['rows'][0]['cliente']);
        self::assertSame('00000042', $page['rows'][0]['numero_visible']);
        self::assertSame('Sin número', $page['rows'][1]['numero_visible']);
        self::assertSame('AUTORIZADO', $page['rows'][0]['estado']);
    }

    public function testListadoFiltraPorEstadoTipoYPeriodo(): void
    {
        self::assertSame(
            [101],
            array_column($this->model->list(1, new ComprobanteFilters(estado: 'RECHAZADO'))['rows'], 'id'),
        );
        self::assertSame(
            [101],
            array_column($this->model->list(1, new ComprobanteFilters(tipo: 1))['rows'], 'id'),
        );
        self::assertSame(
            [100, 101],
            array_column($this->model->list(1, new ComprobanteFilters(from: '2026-11-01', to: '2026-12-31'))['rows'], 'id'),
        );
        self::assertSame(
            [100, 101, 102],
            array_column($this->model->list(1, new ComprobanteFilters(estado: 'ESTADO_INEXISTENTE'))['rows'], 'id'),
            'Un estado inválido se descarta y no filtra; no debe ampliar ni ocultar el listado.',
        );
    }

    public function testListadoBuscaPorClienteNumeroOReferencia(): void
    {
        self::assertSame([100, 101], array_column($this->model->list(1, new ComprobanteFilters(search: 'Acme'))['rows'], 'id'));
        self::assertSame([100], array_column($this->model->list(1, new ComprobanteFilters(search: '42'))['rows'], 'id'));
        self::assertSame([101], array_column($this->model->list(1, new ComprobanteFilters(search: 'fact-b'))['rows'], 'id'));
    }

    public function testListadoPaginaYAcotaLaPaginaFueraDeRango(): void
    {
        $page = $this->model->list(1, new ComprobanteFilters(page: 99, perPage: 1));

        self::assertSame(3, $page['pagination']['totalPages']);
        self::assertSame(3, $page['pagination']['page']);
        self::assertCount(1, $page['rows']);
        self::assertSame(102, $page['rows'][0]['id']);
    }

    public function testFichaTraeRenglonesEHistorialSoloDeLaEmpresa(): void
    {
        $ficha = $this->model->find(1, 100);

        self::assertNotNull($ficha);
        self::assertSame('Empresa Uno', $ficha['empresa']['nombre']);
        self::assertSame('Acme S.A.', $ficha['cliente']['nombre']);
        self::assertSame('CUIT', $ficha['cliente']['tipo_documento_label']);
        self::assertSame('Responsable Inscripto', $ficha['cliente']['condicion_iva_label']);
        self::assertSame('Av. Siempre Viva 742', $ficha['cliente']['direccion']);
        self::assertSame('Posadas', $ficha['cliente']['localidad']);
        self::assertSame('Misiones', $ficha['cliente']['provincia']);
        self::assertSame('Factura C', $ficha['tipo_label']);
        self::assertSame('74123456789012', $ficha['cae']);
        self::assertSame('2026-12-11', $ficha['cae_vencimiento']);
        self::assertSame('2026-11-01', $ficha['fecha_servicio_desde']);
        self::assertSame('2026-11-30', $ficha['fecha_servicio_hasta']);
        self::assertSame('2026-12-11', $ficha['fecha_vencimiento_pago']);
        self::assertSame('100.00', $ficha['imp_neto']);
        self::assertSame('21.00', $ficha['imp_iva']);
        self::assertSame('121.00', $ficha['imp_total']);
        self::assertCount(2, $ficha['renglones']);
        self::assertSame('<strong>Servicio</strong> de transporte', $ficha['renglones'][0]['descripcion'], 'La descripción vuelve como HTML canónico saneado.');
        self::assertSame('<u>Conforme</u>', $ficha['observaciones'], 'Las observaciones del usuario vuelven saneadas, sin el script almacenado.');
        self::assertSame('21.000', $ficha['renglones'][0]['alicuota_porcentaje']);
        self::assertSame('PAWLUK DUBLIN, MARIELA ELISA', $ficha['emisor']['razon_social']);
        self::assertSame('23280597864', $ficha['emisor']['cuit']);
        self::assertSame('20233472035', $ficha['emisor']['cuit_certificado']);
        self::assertCount(1, $ficha['historial']);
        self::assertSame('AUTORIZADO', $ficha['historial'][0]['estado']);
    }

    public function testLaAlicuotaDelRenglonQuedaCongeladaAunqueCambieElCatalogo(): void
    {
        $this->database->table('facturacion_referencias_contables')->where('id', 2)->update(['porcentaje' => '10.500']);

        $ficha = $this->model->find(1, 100);

        self::assertSame('21.000', $ficha['renglones'][0]['alicuota_porcentaje']);
    }

    public function testFichaNoEncuentraComprobantesDeOtraEmpresa(): void
    {
        self::assertNull($this->model->find(2, 100));
        self::assertNull($this->model->find(1, 200));
    }

    public function testFichaDeRechazoConservaElCodigoYElDetalle(): void
    {
        $ficha = $this->model->find(1, 101);

        self::assertNotNull($ficha);
        self::assertSame('RECHAZADO', $ficha['estado']);
        self::assertSame('10016', $ficha['codigo_resultado']);
        self::assertSame('10016', $ficha['historial'][0]['codigo']);
        self::assertSame('El comprobante no cumple con los requisitos.', $ficha['historial'][0]['detalle']);
        self::assertSame('Nota del usuario al emitir', $ficha['observaciones'], 'La observación del usuario es distinta del detalle de ARCA del historial.');
    }

    public function testAutocompleteFiltraPorEmpresaYCalculaPuedeFacturar(): void
    {
        $clientes = $this->model->searchClientes(1, 'Cliente');

        self::assertSame([11], array_column($clientes, 'id'));
        self::assertFalse($clientes[0]['puede_facturar']);

        $acme = $this->model->searchClientes(1, 'Acme');
        self::assertSame([10], array_column($acme, 'id'));
        self::assertTrue($acme[0]['puede_facturar']);
        self::assertSame('30-71234567-8', $acme[0]['documento']);
        self::assertSame(80, $acme[0]['tipo_documento']);
        self::assertSame(1, $acme[0]['condicion_iva_id']);

        self::assertSame([], $this->model->searchClientes(1, 'A'), 'Con menos de dos caracteres no consulta.');
        self::assertSame([], $this->model->searchClientes(1, 'Otra'), 'No expone clientes de otra empresa.');
    }

    public function testAlicuotasYClienteQuedanAcotadosALaEmpresa(): void
    {
        $alicuotas = $this->model->alicuotas(1);

        self::assertSame([2, 1], array_column($alicuotas, 'id'));
        self::assertSame('21.000', $alicuotas[0]['porcentaje']);
        self::assertNull($this->model->alicuota(1, 3), 'La alícuota de otra empresa se comporta como inexistente.');
        self::assertSame('0.000', $this->model->alicuota(1, 1)['porcentaje']);
        self::assertNull($this->model->cliente(1, 20));
        self::assertSame('Acme S.A.', $this->model->cliente(1, 10)['nombre'] ?? null);
    }

    public function testFichaDeFacturaETraeExportacionYRenglonesConDatosDeExportacion(): void
    {
        $this->database->table('comprobantes_venta')->insert([
            'id' => 103, 'empresa_id' => 1, 'cliente_id' => 10, 'tipo_comprobante' => 19,
            'punto_venta' => 1, 'numero' => 50, 'external_reference' => 'fact-e', 'fecha' => '2026-12-15',
            'concepto' => 1, 'moneda' => 'DOL', 'cotizacion' => '1191.7390', 'imp_total' => '90.00',
            'imp_neto' => '90.00', 'imp_iva' => '0.00', 'imp_trib' => '0.00', 'imp_tot_conc' => '0.00',
            'imp_op_ex' => '0.00', 'estado' => 'AUTORIZADO', 'cae' => '74123456789013',
            'cae_vencimiento' => '2026-12-25', 'observaciones' => null, 'anulado' => 0,
            'tipo_expo' => 1, 'dst_cmp' => 200, 'dst_cmp_nombre' => 'Paraguay',
            'domicilio_cliente' => 'Avda. Mariscal López 1234', 'cuit_pais_cliente' => '800123456',
            'id_impositivo' => null, 'forma_pago' => '1', 'incoterms' => 'FOB', 'incoterms_ds' => 'Puerto',
            'idioma_cbte' => 1, 'fecha_pago' => null, 'permiso_existente' => 'N',
        ]);
        $this->database->table('comprobantes_venta_detalle')->insert([
            'id' => 3, 'comprobante_id' => 103, 'secuencia' => 1, 'descripcion' => 'Producto de exportación',
            'cantidad' => '1.0000', 'precio_unitario' => '100.0000', 'importe' => '90.00',
            'alicuota_iva_id' => null, 'alicuota_porcentaje' => '0.000', 'equipo_id' => null,
            'umed' => 1, 'codigo_exportacion' => 'COD-1', 'bonificacion' => '10.00',
        ]);

        $ficha = $this->model->find(1, 103);

        self::assertNotNull($ficha);
        self::assertSame('Factura E', $ficha['tipo_label']);
        self::assertSame(19, $ficha['tipo_comprobante']);
        self::assertSame('Bienes', $ficha['exportacion']['tipo_expo_label']);
        self::assertSame(200, $ficha['exportacion']['dst_cmp']);
        self::assertSame('Paraguay', $ficha['exportacion']['dst_cmp_nombre']);
        self::assertSame('Avda. Mariscal López 1234', $ficha['exportacion']['domicilio_cliente']);
        self::assertSame('800123456', $ficha['exportacion']['cuit_pais_cliente']);
        self::assertSame('FOB', $ficha['exportacion']['incoterms']);
        self::assertSame('Puerto', $ficha['exportacion']['incoterms_ds']);
        self::assertSame('Español', $ficha['exportacion']['idioma_label']);
        self::assertSame('N', $ficha['exportacion']['permiso_existente']);
        self::assertSame(1, $ficha['renglones'][0]['umed']);
        self::assertSame('COD-1', $ficha['renglones'][0]['codigo_exportacion']);
        self::assertSame('10.00', $ficha['renglones'][0]['bonificacion']);

        $listado = $this->model->list(1, new ComprobanteFilters(tipo: 19));
        self::assertSame([103], array_column($listado['rows'], 'id'));
        self::assertSame('Factura E', $listado['rows'][0]['tipo_label']);
        self::assertNull($this->model->find(1, 100)['exportacion'], 'Un comprobante que no es Factura E no trae exportación.');
    }

    public function testClientesDevuelvenCamposDeExportacionYPuedeFacturarExportacion(): void
    {
        $this->database->table('clientes')->insertBatch([
            [
                'id' => 14, 'empresa_id' => 1, 'nombre' => 'Exportadora Sur SRL',
                'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null,
                'condicion_iva_receptor_id' => 9, 'activo' => 1, 'deleted_at' => null,
                'direccion' => null, 'localidad' => null, 'provincia' => null,
                'pais_exportacion_codigo' => '200', 'pais_exportacion_nombre' => 'Paraguay',
                'domicilio_exportacion' => 'Avda. Mariscal López 1234', 'cuit_pais_cliente' => '800123456',
                'id_impositivo_extranjero' => null,
            ],
            [
                'id' => 15, 'empresa_id' => 1, 'nombre' => 'Exportadora Zeta Incompleta',
                'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null,
                'condicion_iva_receptor_id' => 9, 'activo' => 1, 'deleted_at' => null,
                'direccion' => null, 'localidad' => null, 'provincia' => null,
                'pais_exportacion_codigo' => '200', 'pais_exportacion_nombre' => 'Paraguay',
                'domicilio_exportacion' => null, 'cuit_pais_cliente' => null,
                'id_impositivo_extranjero' => null,
            ],
        ]);

        $encontrados = $this->model->searchClientes(1, 'Exportadora');
        self::assertSame([14, 15], array_column($encontrados, 'id'));
        self::assertSame('200', $encontrados[0]['pais_exportacion_codigo']);
        self::assertSame('Paraguay', $encontrados[0]['pais_exportacion_nombre']);
        self::assertSame('Avda. Mariscal López 1234', $encontrados[0]['domicilio_exportacion']);
        self::assertSame('800123456', $encontrados[0]['cuit_pais_cliente']);
        self::assertTrue($encontrados[0]['puede_facturar_exportacion']);
        self::assertFalse($encontrados[1]['puede_facturar_exportacion']);

        $cliente = $this->model->cliente(1, 14);
        self::assertNotNull($cliente);
        self::assertSame('200', $cliente['pais_exportacion_codigo']);
        self::assertSame('Paraguay', $cliente['pais_exportacion_nombre']);
        self::assertSame('Avda. Mariscal López 1234', $cliente['domicilio_exportacion']);
        self::assertSame('800123456', $cliente['cuit_pais_cliente']);
        self::assertNull($cliente['id_impositivo_extranjero']);
        self::assertTrue($cliente['puede_facturar_exportacion']);
        self::assertFalse($this->model->cliente(1, 10)['puede_facturar_exportacion']);
    }

    private function buildSchema(): void
    {
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL, nombre_fantasia TEXT NULL, estado INTEGER DEFAULT 1, deleted_at TEXT NULL)');
        $this->database->query(
            'CREATE TABLE clientes ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre VARCHAR(255) NOT NULL, '
            . 'identificacion_fiscal VARCHAR(50) NULL, identificacion_fiscal_tipo INT NULL, '
            . 'condicion_iva_receptor_id INT NULL, activo TINYINT DEFAULT 1, deleted_at DATETIME NULL, '
            . 'direccion VARCHAR(500) NULL, localidad VARCHAR(255) NULL, provincia VARCHAR(255) NULL, '
            . 'pais_exportacion_codigo VARCHAR(10) NULL, pais_exportacion_nombre VARCHAR(100) NULL, '
            . 'domicilio_exportacion VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, '
            . 'id_impositivo_extranjero VARCHAR(50) NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_referencias_contables ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo_arca INT NOT NULL, '
            . 'nombre VARCHAR(100) NOT NULL, porcentaje DECIMAL(6,3) NOT NULL, activo TINYINT DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, cliente_id INTEGER NOT NULL, '
            . 'tipo_comprobante INT NOT NULL, punto_venta INT NOT NULL, numero INT NULL, '
            . 'external_reference VARCHAR(64) NOT NULL, fecha DATE NOT NULL, concepto INT NOT NULL, '
            . "moneda VARCHAR(3) NOT NULL DEFAULT 'PES', cotizacion DECIMAL(18,4) NOT NULL DEFAULT 1, "
            . 'imp_total DECIMAL(18,2) NOT NULL DEFAULT 0, imp_neto DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_iva DECIMAL(18,2) NOT NULL DEFAULT 0, imp_trib DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . 'imp_tot_conc DECIMAL(18,2) NOT NULL DEFAULT 0, imp_op_ex DECIMAL(18,2) NOT NULL DEFAULT 0, '
            . "estado VARCHAR(20) NOT NULL DEFAULT 'BORRADOR', cae VARCHAR(20) NULL, "
            . 'cae_vencimiento DATE NULL, observaciones TEXT NULL, anulado TINYINT DEFAULT 0, '
            . 'anulacion_motivo VARCHAR(255) NULL, emisor_cuit VARCHAR(11) NULL, '
            . 'emisor_razon_social VARCHAR(180) NULL, emisor_domicilio VARCHAR(240) NULL, '
            . 'emisor_condicion_iva_id INT NULL, emisor_ingresos_brutos VARCHAR(40) NULL, '
            . 'emisor_inicio_actividades DATE NULL, emisor_cuit_certificado VARCHAR(11) NULL, '
            . 'fecha_servicio_desde DATE NULL, fecha_servicio_hasta DATE NULL, fecha_vencimiento_pago DATE NULL, '
            . 'tipo_expo TINYINT NULL, dst_cmp INT NULL, dst_cmp_nombre VARCHAR(100) NULL, '
            . 'domicilio_cliente VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, id_impositivo VARCHAR(50) NULL, '
            . 'forma_pago VARCHAR(50) NULL, incoterms VARCHAR(3) NULL, incoterms_ds VARCHAR(20) NULL, '
            . 'idioma_cbte TINYINT NULL, fecha_pago DATE NULL, permiso_existente VARCHAR(1) NULL, '
            . 'created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_detalle ('
            . 'id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL, secuencia INT NOT NULL, '
            . 'descripcion TEXT NOT NULL, cantidad DECIMAL(18,4) NOT NULL, '
            . 'precio_unitario DECIMAL(18,4) NOT NULL, importe DECIMAL(18,2) NOT NULL, '
            . 'alicuota_iva_id INT NULL, alicuota_porcentaje DECIMAL(6,3) NULL, equipo_id INT NULL, '
            . 'umed INT NULL, codigo_exportacion VARCHAR(50) NULL, bonificacion DECIMAL(18,2) NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_estados ('
            . 'id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL, estado VARCHAR(20) NOT NULL, '
            . 'fecha DATETIME NOT NULL, codigo VARCHAR(20) NULL, detalle TEXT NULL)'
        );
    }

    private function seed(): void
    {
        $this->database->table('empresas')->insertBatch([
            ['id' => 1, 'razon_social' => 'Empresa Uno S.A.', 'nombre_fantasia' => 'Empresa Uno'],
            ['id' => 2, 'razon_social' => 'Empresa Dos S.A.', 'nombre_fantasia' => 'Empresa Dos'],
        ]);
        $this->database->table('clientes')->insertBatch([
            ['id' => 10, 'empresa_id' => 1, 'nombre' => 'Acme S.A.', 'identificacion_fiscal' => '30-71234567-8', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => null, 'direccion' => 'Av. Siempre Viva 742', 'localidad' => 'Posadas', 'provincia' => 'Misiones'],
            ['id' => 11, 'empresa_id' => 1, 'nombre' => 'Cliente Incompleto', 'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null, 'condicion_iva_receptor_id' => null, 'activo' => 1, 'deleted_at' => null, 'direccion' => null, 'localidad' => null, 'provincia' => null],
            ['id' => 12, 'empresa_id' => 1, 'nombre' => 'Cliente Inactivo', 'identificacion_fiscal' => '20111111112', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 0, 'deleted_at' => null, 'direccion' => null, 'localidad' => null, 'provincia' => null],
            ['id' => 13, 'empresa_id' => 1, 'nombre' => 'Cliente Dado de Baja', 'identificacion_fiscal' => '20111111113', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => '2026-01-01 00:00:00', 'direccion' => null, 'localidad' => null, 'provincia' => null],
            ['id' => 20, 'empresa_id' => 2, 'nombre' => 'Otra Empresa SRL', 'identificacion_fiscal' => '20111111114', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'activo' => 1, 'deleted_at' => null, 'direccion' => null, 'localidad' => null, 'provincia' => null],
        ]);
        $this->database->table('facturacion_referencias_contables')->insertBatch([
            ['id' => 1, 'empresa_id' => 1, 'codigo_arca' => 3, 'nombre' => 'IVA 0%', 'porcentaje' => '0.000', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 1, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
            ['id' => 3, 'empresa_id' => 2, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
        ]);
        $this->database->table('comprobantes_venta')->insertBatch([
            [
                'id' => 100, 'empresa_id' => 1, 'cliente_id' => 10, 'tipo_comprobante' => 11,
                'punto_venta' => 1, 'numero' => 42, 'external_reference' => 'fact-a', 'fecha' => '2026-12-01',
                'concepto' => 2, 'moneda' => 'PES', 'cotizacion' => '1.0000', 'imp_total' => '121.00',
                'fecha_servicio_desde' => '2026-11-01', 'fecha_servicio_hasta' => '2026-11-30',
                'fecha_vencimiento_pago' => '2026-12-11',
                'imp_neto' => '100.00', 'imp_iva' => '21.00', 'imp_trib' => '0.00', 'imp_tot_conc' => '0.00',
                'imp_op_ex' => '0.00', 'estado' => 'AUTORIZADO', 'cae' => '74123456789012',
                'cae_vencimiento' => '2026-12-11', 'observaciones' => '<script>alert(1)</script><u>Conforme</u>', 'anulado' => 0,
                'anulacion_motivo' => null,
                'emisor_cuit' => '23280597864', 'emisor_razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
                'emisor_domicilio' => 'Concepción del Uruguay 2064', 'emisor_condicion_iva_id' => 1,
                'emisor_ingresos_brutos' => '9146718849', 'emisor_inicio_actividades' => '2009-07-01',
                'emisor_cuit_certificado' => '20233472035',
                'created_at' => null, 'updated_at' => null,
            ],
            [
                'id' => 101, 'empresa_id' => 1, 'cliente_id' => 10, 'tipo_comprobante' => 1,
                'punto_venta' => 2, 'numero' => null, 'external_reference' => 'fact-b', 'fecha' => '2026-11-15',
                'concepto' => 1, 'moneda' => 'PES', 'cotizacion' => '1.0000', 'imp_total' => '0.00',
                'imp_neto' => '0.00', 'imp_iva' => '0.00', 'imp_trib' => '0.00', 'imp_tot_conc' => '0.00',
                'imp_op_ex' => '0.00', 'estado' => 'RECHAZADO', 'cae' => null, 'cae_vencimiento' => null,
                'fecha_servicio_desde' => null, 'fecha_servicio_hasta' => null, 'fecha_vencimiento_pago' => null,
                'observaciones' => 'Nota del usuario al emitir', 'anulado' => 0,
                'anulacion_motivo' => null,
                'emisor_cuit' => null, 'emisor_razon_social' => null, 'emisor_domicilio' => null,
                'emisor_condicion_iva_id' => null, 'emisor_ingresos_brutos' => null,
                'emisor_inicio_actividades' => null, 'emisor_cuit_certificado' => null,
                'created_at' => null, 'updated_at' => null,
            ],
            [
                'id' => 102, 'empresa_id' => 1, 'cliente_id' => 11, 'tipo_comprobante' => 11,
                'punto_venta' => 1, 'numero' => 43, 'external_reference' => 'fact-c', 'fecha' => '2026-10-01',
                'concepto' => 1, 'moneda' => 'PES', 'cotizacion' => '1.0000', 'imp_total' => '50.00',
                'imp_neto' => '50.00', 'imp_iva' => '0.00', 'imp_trib' => '0.00', 'imp_tot_conc' => '0.00',
                'imp_op_ex' => '0.00', 'estado' => 'PENDIENTE', 'cae' => null, 'cae_vencimiento' => null,
                'fecha_servicio_desde' => null, 'fecha_servicio_hasta' => null, 'fecha_vencimiento_pago' => null,
                'observaciones' => null, 'anulado' => 0, 'anulacion_motivo' => null,
                'emisor_cuit' => null, 'emisor_razon_social' => null, 'emisor_domicilio' => null,
                'emisor_condicion_iva_id' => null, 'emisor_ingresos_brutos' => null,
                'emisor_inicio_actividades' => null, 'emisor_cuit_certificado' => null,
                'created_at' => null, 'updated_at' => null,
            ],
            [
                'id' => 200, 'empresa_id' => 2, 'cliente_id' => 20, 'tipo_comprobante' => 11,
                'punto_venta' => 1, 'numero' => 44, 'external_reference' => 'fact-d', 'fecha' => '2026-12-01',
                'concepto' => 1, 'moneda' => 'PES', 'cotizacion' => '1.0000', 'imp_total' => '999.00',
                'imp_neto' => '999.00', 'imp_iva' => '0.00', 'imp_trib' => '0.00', 'imp_tot_conc' => '0.00',
                'imp_op_ex' => '0.00', 'estado' => 'AUTORIZADO', 'cae' => '74999999999999',
                'cae_vencimiento' => '2026-12-11', 'observaciones' => null, 'anulado' => 0,
                'fecha_servicio_desde' => null, 'fecha_servicio_hasta' => null, 'fecha_vencimiento_pago' => null,
                'anulacion_motivo' => null,
                'emisor_cuit' => null, 'emisor_razon_social' => null, 'emisor_domicilio' => null,
                'emisor_condicion_iva_id' => null, 'emisor_ingresos_brutos' => null,
                'emisor_inicio_actividades' => null, 'emisor_cuit_certificado' => null,
                'created_at' => null, 'updated_at' => null,
            ],
        ]);
        $this->database->table('comprobantes_venta_detalle')->insertBatch([
            ['id' => 1, 'comprobante_id' => 100, 'secuencia' => 1, 'descripcion' => '<b>Servicio</b> de transporte', 'cantidad' => '1.0000', 'precio_unitario' => '100.0000', 'importe' => '100.00', 'alicuota_iva_id' => 2, 'alicuota_porcentaje' => '21.000', 'equipo_id' => null],
            ['id' => 2, 'comprobante_id' => 100, 'secuencia' => 2, 'descripcion' => 'Flete adicional', 'cantidad' => '1.0000', 'precio_unitario' => '0.0000', 'importe' => '0.00', 'alicuota_iva_id' => 1, 'alicuota_porcentaje' => '0.000', 'equipo_id' => null],
        ]);
        $this->database->table('comprobantes_venta_estados')->insertBatch([
            ['id' => 1, 'comprobante_id' => 100, 'estado' => 'AUTORIZADO', 'fecha' => '2026-12-01 10:00:00', 'codigo' => null, 'detalle' => null],
            ['id' => 2, 'comprobante_id' => 101, 'estado' => 'RECHAZADO', 'fecha' => '2026-11-15 11:00:00', 'codigo' => '10016', 'detalle' => 'El comprobante no cumple con los requisitos.'],
        ]);
    }
}
