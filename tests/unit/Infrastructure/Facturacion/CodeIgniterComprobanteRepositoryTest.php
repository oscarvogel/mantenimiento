<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Facturacion;

use App\Domain\Facturacion\AlicuotaIva;
use App\Domain\Facturacion\Cantidad;
use App\Domain\Facturacion\Comprobante;
use App\Domain\Facturacion\DetalleComprobante;
use App\Domain\Facturacion\Exportacion;
use App\Domain\Facturacion\Importe;
use App\Domain\Facturacion\PrecioUnitario;
use App\Domain\Facturacion\ReferenciaExterna;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteRepository;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use DateTimeImmutable;

/**
 * El schema de SQLite replica el tipo real de las columnas de las migraciones
 * de H1: `estado` es VARCHAR, los importes son DECIMAL y las fechas DATE. Así
 * una consulta que pase en verde no devuelve cero filas en MariaDB por haber
 * tratado un estado como número.
 */
final class CodeIgniterComprobanteRepositoryTest extends CIUnitTestCase
{
    private $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El repositorio de comprobantes requiere sqlite3.');
        }

        parent::setUp();
        $this->database = Database::connect('tests');
        $this->database->setPrefix('');
        $this->database->initialize();

        $this->dropTables();
        $this->createTables();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->database->resetDataCache();
        parent::tearDown();
    }

    public function testPersisteYObtieneElBorradorConSusRenglones(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba());

        self::assertSame(1, $this->database->table('comprobantes_venta')->countAllResults());
        self::assertSame(2, $this->database->table('comprobantes_venta_detalle')->countAllResults());

        $comprobante = $repositorio->findByExternalReference(7, 'repo-ref-1');

        self::assertNotNull($comprobante);
        self::assertSame($id, $comprobante->id());
        self::assertSame(7, $comprobante->empresaId());
        self::assertSame(Comprobante::BORRADOR, $comprobante->estado());
        self::assertNull($comprobante->numero());
        self::assertSame('200.00', $comprobante->impNeto()->valor());
        self::assertSame('42.00', $comprobante->impIva()->valor());
        self::assertSame('242.00', $comprobante->impTotal()->valor());
        self::assertCount(2, $comprobante->renglones());
        self::assertSame('21.000', $comprobante->renglones()[0]->alicuotaPorcentaje());
        self::assertSame('100.00', $comprobante->renglones()[0]->importe()->valor());
        self::assertSame('100.00', $comprobante->renglones()[1]->importe()->valor());
    }

    public function testPersisteElSnapshotDelEmisorYLaAlicuotaDelRenglon(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba(), [
            'emisor_cuit' => '23280597864',
            'emisor_razon_social' => 'PAWLUK DUBLIN, MARIELA ELISA',
            'emisor_domicilio' => 'Concepción del Uruguay 2064',
            'emisor_condicion_iva_id' => 1,
            'emisor_ingresos_brutos' => '9146718849',
            'emisor_inicio_actividades' => '2009-07-01',
            'emisor_cuit_certificado' => '20233472035',
        ]);

        $cabecera = $this->database->table('comprobantes_venta')->where('id', $id)->get()->getRowArray();
        self::assertSame('23280597864', $cabecera['emisor_cuit']);
        self::assertSame('PAWLUK DUBLIN, MARIELA ELISA', $cabecera['emisor_razon_social']);
        self::assertSame('20233472035', $cabecera['emisor_cuit_certificado']);

        $renglon = $this->database->table('comprobantes_venta_detalle')->where('comprobante_id', $id)->orderBy('secuencia', 'ASC')->get()->getRowArray();
        self::assertSame('21.000', number_format((float) $renglon['alicuota_porcentaje'], 3, '.', ''));

        $comprobante = $repositorio->findForUpdate(7, $id);
        self::assertSame('21.000', $comprobante?->renglones()[0]->alicuotaPorcentaje());
        self::assertSame(5, $comprobante?->renglones()[0]->alicuotaCodigoArca(), 'Al reconstituir se recupera el código de ARCA del catálogo.');
    }

    public function testGuardaLaAutorizacionYNoDuplicaElHistorial(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba());

        $comprobante = $repositorio->findForUpdate(7, $id);
        self::assertNotNull($comprobante);

        $comprobante->autorizar(
            42,
            '74123456789012',
            new DateTimeImmutable('2027-01-01'),
            new DateTimeImmutable('2026-12-11 10:00:00'),
            'OK',
            'Comprobante autorizado por ARCA',
        );
        $repositorio->save($comprobante);
        $repositorio->save($comprobante);

        $persistido = $repositorio->findForUpdate(7, $id);

        self::assertNotNull($persistido);
        self::assertSame(Comprobante::AUTORIZADO, $persistido->estado());
        self::assertSame(42, $persistido->numero());
        self::assertSame('74123456789012', $persistido->cae());
        self::assertCount(1, $persistido->historial());
        self::assertSame('OK', $persistido->ultimoEstado()?->codigo());
        self::assertSame(1, $this->database->table('comprobantes_venta_estados')->countAllResults());
    }

    public function testCadaTransicionDejaSuFilaEnElHistorial(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba());

        $comprobante = $repositorio->findForUpdate(7, $id);
        self::assertNotNull($comprobante);

        $comprobante->marcarPendiente(null, 'Estado incierto', new DateTimeImmutable('2026-12-11 10:00:00'));
        $repositorio->save($comprobante);

        $comprobante = $repositorio->findForUpdate(7, $id);
        self::assertNotNull($comprobante);
        $comprobante->autorizar(42, '74123456789012', null, new DateTimeImmutable('2026-12-11 10:05:00'));
        $repositorio->save($comprobante);

        $persistido = $repositorio->findForUpdate(7, $id);

        self::assertNotNull($persistido);
        self::assertCount(2, $persistido->historial());
        self::assertSame(Comprobante::PENDIENTE, $persistido->historial()[0]->estado());
        self::assertSame(Comprobante::AUTORIZADO, $persistido->historial()[1]->estado());
        self::assertSame(2, $this->database->table('comprobantes_venta_estados')->countAllResults());
    }

    public function testNoLeeUnComprobanteDeOtraEmpresa(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $idSiete = $repositorio->createDraft($this->comprobanteDePrueba(7, 5, 55, 'ref-compartida'));
        $idOcho = $repositorio->createDraft($this->comprobanteDePrueba(8, 6, 56, 'ref-compartida'));

        self::assertSame($idSiete, $repositorio->findByExternalReference(7, 'ref-compartida')?->id());
        self::assertSame($idOcho, $repositorio->findByExternalReference(8, 'ref-compartida')?->id());
        self::assertNull($repositorio->findForUpdate(7, $idOcho));
        self::assertNull($repositorio->findForUpdate(8, $idSiete));
    }

    public function testLaReferenciaExternaEsUnicaPorEmpresa(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $repositorio->createDraft($this->comprobanteDePrueba(7, 5, 55, 'ref-unica'));

        $this->expectException(DatabaseException::class);

        $repositorio->createDraft($this->comprobanteDePrueba(7, 5, 55, 'ref-unica'));
    }

    public function testPersisteYLeeLasFechasDeServicio(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft(Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 11,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('repo-servicios'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 2,
            renglones: [
                new DetalleComprobante(
                    1,
                    'Servicio de transporte',
                    Cantidad::desdeString('1.0000'),
                    PrecioUnitario::desdeString('100.0000'),
                    new AlicuotaIva(55, '21.000'),
                ),
            ],
            fechaServicioDesde: new DateTimeImmutable('2026-11-01'),
            fechaServicioHasta: new DateTimeImmutable('2026-11-30'),
            fechaVencimientoPago: new DateTimeImmutable('2026-12-11'),
        ));

        $persistido = $repositorio->findForUpdate(7, $id);

        self::assertNotNull($persistido);
        self::assertSame('2026-11-01', $persistido->fechaServicioDesde()?->format('Y-m-d'));
        self::assertSame('2026-11-30', $persistido->fechaServicioHasta()?->format('Y-m-d'));
        self::assertSame('2026-12-11', $persistido->fechaVencimientoPago()?->format('Y-m-d'));
    }

    public function testUnComprobanteSinFechasDeServicioSeLeeConNull(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba());

        $persistido = $repositorio->findForUpdate(7, $id);

        self::assertNotNull($persistido);
        self::assertNull($persistido->fechaServicioDesde());
        self::assertNull($persistido->fechaServicioHasta());
        self::assertNull($persistido->fechaVencimientoPago());
    }

    public function testPersisteYReconstituyeFacturaEConExportacionEncabezadoYDetalle(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $exportacion = Exportacion::desde(
            tipoExpo: 1,
            dstCmp: 200,
            dstCmpNombre: 'Paraguay',
            domicilioCliente: 'Avda. Mariscal López 1234',
            cuitPaisCliente: '800123456',
            idImpositivo: null,
            formaPago: '1',
            incoterms: 'FOB',
            incotermsDs: 'Puerto',
            idiomaCbte: 1,
            fechaPago: null,
            permisoExistente: null,
            fechaComprobante: new DateTimeImmutable('2026-12-11'),
        );
        $comprobante = Comprobante::crearBorrador(
            empresaId: 7,
            clienteId: 5,
            tipoComprobante: 19,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde('repo-fact-e'),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: [
                new DetalleComprobante(
                    1,
                    'Producto de exportación',
                    Cantidad::desdeString('1.0000'),
                    PrecioUnitario::desdeString('100.0000'),
                    new AlicuotaIva(null, '0.000', 3),
                    null,
                    null,
                    1,
                    'COD-1',
                    Importe::desdeString('10.00'),
                ),
            ],
            moneda: 'DOL',
            cotizacion: '1191.7390',
            exportacion: $exportacion,
        );

        $id = $repositorio->createDraft($comprobante);

        $cabecera = $this->database->table('comprobantes_venta')->where('id', $id)->get()->getRowArray();
        self::assertSame(1, (int) $cabecera['tipo_expo']);
        self::assertSame(200, (int) $cabecera['dst_cmp']);
        self::assertSame('Paraguay', $cabecera['dst_cmp_nombre']);
        self::assertSame('Avda. Mariscal López 1234', $cabecera['domicilio_cliente']);
        self::assertSame('800123456', $cabecera['cuit_pais_cliente']);
        self::assertNull($cabecera['id_impositivo']);
        self::assertSame('1', $cabecera['forma_pago']);
        self::assertSame('FOB', $cabecera['incoterms']);
        self::assertSame('Puerto', $cabecera['incoterms_ds']);
        self::assertSame(1, (int) $cabecera['idioma_cbte']);
        self::assertNull($cabecera['fecha_pago']);
        self::assertSame('N', $cabecera['permiso_existente']);

        $detalle = $this->database->table('comprobantes_venta_detalle')->where('comprobante_id', $id)->get()->getRowArray();
        self::assertNull($detalle['alicuota_iva_id']);
        self::assertSame('0.000', number_format((float) $detalle['alicuota_porcentaje'], 3, '.', ''));
        self::assertSame(1, (int) $detalle['umed']);
        self::assertSame('COD-1', $detalle['codigo_exportacion']);
        self::assertSame('10.00', number_format((float) $detalle['bonificacion'], 2, '.', ''));

        $persistido = $repositorio->findForUpdate(7, $id);
        self::assertNotNull($persistido);
        self::assertSame(19, $persistido->tipoComprobante());
        self::assertSame('DOL', $persistido->moneda());
        self::assertSame('90.00', $persistido->impTotal()->valor());
        self::assertSame('0.00', $persistido->impIva()->valor());
        self::assertNotNull($persistido->exportacion());
        self::assertSame(200, $persistido->exportacion()?->dstCmp());
        self::assertSame('N', $persistido->exportacion()?->permisoExistente());
        self::assertSame(1, $persistido->renglones()[0]->umed());
        self::assertSame('COD-1', $persistido->renglones()[0]->codigoExportacion());
        self::assertSame('10.00', $persistido->renglones()[0]->bonificacion()->valor());
        self::assertSame('90.00', $persistido->renglones()[0]->importe()->valor());

        $persistido->autorizar(42, '74123456789012', null, new DateTimeImmutable('2026-12-11 10:00:00'));
        $repositorio->save($persistido);
        $cabeceraPosterior = $this->database->table('comprobantes_venta')->where('id', $id)->get()->getRowArray();
        self::assertSame(200, (int) $cabeceraPosterior['dst_cmp'], 'save() no cambia los datos de exportación.');
        self::assertSame('FOB', $cabeceraPosterior['incoterms']);
    }

    public function testUnComprobanteQueNoEsFacturaEPersisteExportacionEnNullYBonificacionCero(): void
    {
        $repositorio = new CodeIgniterComprobanteRepository($this->database);
        $id = $repositorio->createDraft($this->comprobanteDePrueba());

        $cabecera = $this->database->table('comprobantes_venta')->where('id', $id)->get()->getRowArray();
        self::assertNull($cabecera['tipo_expo']);
        self::assertNull($cabecera['dst_cmp']);
        self::assertNull($cabecera['fecha_pago']);

        $detalle = $this->database->table('comprobantes_venta_detalle')->where('comprobante_id', $id)->orderBy('secuencia', 'ASC')->get()->getRowArray();
        self::assertNull($detalle['umed']);
        self::assertNull($detalle['codigo_exportacion']);
        self::assertSame('0.00', number_format((float) $detalle['bonificacion'], 2, '.', ''));

        $persistido = $repositorio->findForUpdate(7, $id);
        self::assertNull($persistido?->exportacion());
        self::assertNull($persistido?->renglones()[0]->umed());
        self::assertSame('0.00', $persistido?->renglones()[0]->bonificacion()->valor());
    }

    private function comprobanteDePrueba(
        int $empresaId = 7,
        int $clienteId = 5,
        int $alicuotaId = 55,
        string $referencia = 'repo-ref-1',
    ): Comprobante {
        $renglones = [
            new DetalleComprobante(
                1,
                'Servicio A',
                Cantidad::desdeString('1.0000'),
                PrecioUnitario::desdeString('100.0000'),
                new AlicuotaIva($alicuotaId, '21.000'),
            ),
            new DetalleComprobante(
                2,
                'Servicio B',
                Cantidad::desdeString('2.0000'),
                PrecioUnitario::desdeString('50.0000'),
                new AlicuotaIva($alicuotaId, '21.000'),
            ),
        ];

        return Comprobante::crearBorrador(
            empresaId: $empresaId,
            clienteId: $clienteId,
            tipoComprobante: 6,
            puntoVenta: 1,
            referenciaExterna: ReferenciaExterna::desde($referencia),
            fecha: new DateTimeImmutable('2026-12-11'),
            concepto: 1,
            renglones: $renglones,
        );
    }

    private function createTables(): void
    {
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social VARCHAR(255))');
        $this->database->query(
            'CREATE TABLE clientes ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre VARCHAR(255) NOT NULL,'
            . 'identificacion_fiscal VARCHAR(50) NULL, identificacion_fiscal_tipo INT NULL,'
            . 'condicion_iva_receptor_id INT NULL, deleted_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE facturacion_referencias_contables ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo_arca INT NOT NULL,'
            . 'nombre VARCHAR(100) NOT NULL, porcentaje DECIMAL(6,3) NOT NULL, activo TINYINT NOT NULL DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, cliente_id INTEGER NOT NULL,'
            . 'tipo_comprobante INT NOT NULL, punto_venta INT NOT NULL, numero INT NULL,'
            . 'external_reference VARCHAR(64) NOT NULL, fecha DATE NOT NULL, concepto INT NOT NULL,'
            . "moneda VARCHAR(3) NOT NULL DEFAULT 'PES', cotizacion DECIMAL(18,4) NOT NULL DEFAULT 1,"
            . 'imp_total DECIMAL(18,2) NOT NULL DEFAULT 0, imp_neto DECIMAL(18,2) NOT NULL DEFAULT 0,'
            . 'imp_iva DECIMAL(18,2) NOT NULL DEFAULT 0, imp_trib DECIMAL(18,2) NOT NULL DEFAULT 0,'
            . 'imp_tot_conc DECIMAL(18,2) NOT NULL DEFAULT 0, imp_op_ex DECIMAL(18,2) NOT NULL DEFAULT 0,'
            . "estado VARCHAR(20) NOT NULL DEFAULT 'BORRADOR', cae VARCHAR(20) NULL, cae_vencimiento DATE NULL,"
            . 'observaciones TEXT NULL, anulado TINYINT NOT NULL DEFAULT 0, anulacion_motivo VARCHAR(255) NULL,'
            . 'emisor_cuit VARCHAR(11) NULL, emisor_razon_social VARCHAR(180) NULL, emisor_domicilio VARCHAR(240) NULL,'
            . 'emisor_condicion_iva_id INT NULL, emisor_ingresos_brutos VARCHAR(40) NULL, emisor_inicio_actividades DATE NULL,'
            . 'emisor_cuit_certificado VARCHAR(11) NULL, fecha_servicio_desde DATE NULL, '
            . 'fecha_servicio_hasta DATE NULL, fecha_vencimiento_pago DATE NULL, '
            . 'tipo_expo TINYINT NULL, dst_cmp INT NULL, dst_cmp_nombre VARCHAR(100) NULL, '
            . 'domicilio_cliente VARCHAR(300) NULL, cuit_pais_cliente VARCHAR(11) NULL, id_impositivo VARCHAR(50) NULL, '
            . 'forma_pago VARCHAR(50) NULL, incoterms VARCHAR(3) NULL, incoterms_ds VARCHAR(20) NULL, '
            . 'idioma_cbte TINYINT NULL, fecha_pago DATE NULL, permiso_existente VARCHAR(1) NULL, '
            . 'created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE UNIQUE INDEX uq_comprobantes_venta_numero'
            . ' ON comprobantes_venta (empresa_id, tipo_comprobante, punto_venta, numero)'
        );
        $this->database->query(
            'CREATE UNIQUE INDEX uq_comprobantes_venta_referencia'
            . ' ON comprobantes_venta (empresa_id, external_reference)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_detalle ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, comprobante_id INTEGER NOT NULL, secuencia INT NOT NULL,'
            . 'descripcion TEXT NOT NULL, cantidad DECIMAL(18,4) NOT NULL,'
            . 'precio_unitario DECIMAL(18,4) NOT NULL, importe DECIMAL(18,2) NOT NULL,'
            . 'alicuota_iva_id INT NULL, alicuota_porcentaje DECIMAL(6,3) NULL, equipo_id INT NULL,'
            . 'umed INT NULL, codigo_exportacion VARCHAR(50) NULL, bonificacion DECIMAL(18,2) NULL)'
        );
        $this->database->query(
            'CREATE UNIQUE INDEX uq_comprobantes_venta_detalle_secuencia'
            . ' ON comprobantes_venta_detalle (comprobante_id, secuencia)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_estados ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, comprobante_id INTEGER NOT NULL,'
            . 'estado VARCHAR(20) NOT NULL, fecha DATETIME NOT NULL, codigo VARCHAR(20) NULL, detalle TEXT NULL)'
        );
    }

    private function seed(): void
    {
        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa de prueba'],
            ['id' => 8, 'razon_social' => 'Otra empresa'],
        ]);
        $this->database->table('clientes')->insertBatch([
            ['id' => 5, 'empresa_id' => 7, 'nombre' => 'Cliente de la empresa 7'],
            ['id' => 6, 'empresa_id' => 8, 'nombre' => 'Cliente de la empresa 8'],
        ]);
        $this->database->table('facturacion_referencias_contables')->insertBatch([
            ['id' => 55, 'empresa_id' => 7, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
            ['id' => 56, 'empresa_id' => 8, 'codigo_arca' => 5, 'nombre' => 'IVA 21%', 'porcentaje' => '21.000', 'activo' => 1],
        ]);
    }

    private function dropTables(): void
    {
        foreach ([
            'comprobantes_venta_estados',
            'comprobantes_venta_detalle',
            'comprobantes_venta',
            'facturacion_referencias_contables',
            'clientes',
            'empresas',
        ] as $tabla) {
            $this->database->query('DROP TABLE IF EXISTS ' . $tabla);
        }
    }
}
