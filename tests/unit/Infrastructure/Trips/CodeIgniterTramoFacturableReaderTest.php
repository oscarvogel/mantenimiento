<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Trips;

use App\Infrastructure\Trips\CodeIgniterTramoFacturableReader;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Tipos reales de las migraciones: `flete_facturacion_ars` es DECIMAL(18,4) y
 * `fecha_fin` DATE. El schema de SQLite debe replicarlos para que la consulta
 * no pase en verde devolviendo cero filas en MySQL.
 */
final class CodeIgniterTramoFacturableReaderTest extends TestCase
{
    private BaseConnection $database;
    private CodeIgniterTramoFacturableReader $reader;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del lector de tramos requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL, nombre_fantasia TEXT NULL)');
        $this->database->query(
            'CREATE TABLE viajes_operativos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
                numero INTEGER NOT NULL, estado VARCHAR(20) NOT NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE viaje_operativo_tramos (
                id INTEGER PRIMARY KEY, viaje_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL,
                sucursal_id INTEGER NOT NULL, orden INTEGER NOT NULL, cliente_id INTEGER NULL,
                origen VARCHAR(200) NOT NULL, destino VARCHAR(200) NOT NULL, fecha_fin DATE NULL,
                moneda CHAR(3) NOT NULL DEFAULT \'ARS\', cotizacion DECIMAL(18,6) NOT NULL DEFAULT 1,
                flete_facturacion DECIMAL(18,4) NOT NULL DEFAULT 0,
                flete_facturacion_ars DECIMAL(18,4) NOT NULL DEFAULT 0, anulado_at DATETIME NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE clientes (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre VARCHAR(255) NOT NULL,
                identificacion_fiscal VARCHAR(50) NULL, identificacion_fiscal_tipo INT NULL,
                condicion_iva_receptor_id INT NULL, deleted_at DATETIME NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, numero INTEGER NULL,
                estado VARCHAR(20) NOT NULL, cae VARCHAR(20) NULL, external_reference VARCHAR(64) NOT NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_viajes (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, comprobante_id INTEGER NOT NULL,
                viaje_id INTEGER NOT NULL, tramo_id INTEGER NOT NULL, cliente_id INTEGER NOT NULL,
                importe_facturado DECIMAL(18,2) NOT NULL, created_at DATETIME NULL
            )'
        );

        $this->database->table('empresas')->insertBatch([
            ['id' => 5, 'razon_social' => 'TSA S.A.', 'nombre_fantasia' => 'TSA'],
            ['id' => 6, 'razon_social' => 'Otra S.A.', 'nombre_fantasia' => 'Otra'],
        ]);
        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 9, 'estado' => 'EN_CURSO'],
            ['id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 10, 'estado' => 'CANCELADO'],
            ['id' => 3, 'empresa_id' => 6, 'sucursal_id' => 20, 'numero' => 11, 'estado' => 'EN_CURSO'],
        ]);
        $this->database->table('clientes')->insertBatch([
            ['id' => 5, 'empresa_id' => 5, 'nombre' => 'Cliente Sur', 'identificacion_fiscal' => '30-71234567-8', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'deleted_at' => null],
            ['id' => 6, 'empresa_id' => 5, 'nombre' => 'Cliente sin fiscal', 'identificacion_fiscal' => null, 'identificacion_fiscal_tipo' => null, 'condicion_iva_receptor_id' => null, 'deleted_at' => null],
            ['id' => 7, 'empresa_id' => 6, 'nombre' => 'Cliente ajeno', 'identificacion_fiscal' => '20111111112', 'identificacion_fiscal_tipo' => 80, 'condicion_iva_receptor_id' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('comprobantes_venta')->insertBatch([
            ['id' => 100, 'empresa_id' => 5, 'numero' => 42, 'estado' => 'AUTORIZADO', 'cae' => '74123456789012', 'external_reference' => 'ref-14'],
            ['id' => 101, 'empresa_id' => 5, 'numero' => null, 'estado' => 'PENDIENTE', 'cae' => null, 'external_reference' => 'ref-15'],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 11, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'cliente_id' => 5, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '1000.0000', 'anulado_at' => null],
            ['id' => 12, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2, 'cliente_id' => 5, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'fecha_fin' => null, 'flete_facturacion_ars' => '500.0000', 'anulado_at' => null],
            ['id' => 13, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 3, 'cliente_id' => 5, 'origen' => 'Mendoza', 'destino' => 'Salta', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '700.0000', 'anulado_at' => '2026-12-11 10:00:00'],
            ['id' => 14, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 4, 'cliente_id' => 5, 'origen' => 'Salta', 'destino' => 'Jujuy', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '800.0000', 'anulado_at' => null],
            ['id' => 15, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 5, 'cliente_id' => 5, 'origen' => 'Jujuy', 'destino' => 'Tucumán', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '900.0000', 'anulado_at' => null],
            ['id' => 16, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 6, 'cliente_id' => 6, 'origen' => 'Tucumán', 'destino' => 'Catamarca', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '600.0000', 'anulado_at' => null],
            ['id' => 17, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 7, 'cliente_id' => 5, 'origen' => 'Catamarca', 'destino' => 'La Rioja', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '0.0000', 'anulado_at' => null],
            ['id' => 18, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 8, 'cliente_id' => null, 'origen' => 'La Rioja', 'destino' => 'San Juan', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '400.0000', 'anulado_at' => null],
            ['id' => 30, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'cliente_id' => 5, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '1000.0000', 'anulado_at' => null],
            ['id' => 21, 'viaje_id' => 3, 'empresa_id' => 6, 'sucursal_id' => 20, 'orden' => 1, 'cliente_id' => 7, 'origen' => 'Posadas', 'destino' => 'Encarnación', 'fecha_fin' => '2026-12-11', 'flete_facturacion_ars' => '1000.0000', 'anulado_at' => null],
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 19, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 9, 'cliente_id' => 5,
            'origen' => 'San Juan', 'destino' => 'Mendoza', 'fecha_fin' => '2026-12-11',
            'moneda' => 'USD', 'cotizacion' => '1000.000000', 'flete_facturacion' => '5000.0000',
            'flete_facturacion_ars' => '5000000.0000', 'anulado_at' => null,
        ]);
        $this->database->table('comprobantes_venta_viajes')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'comprobante_id' => 100, 'viaje_id' => 1, 'tramo_id' => 14, 'cliente_id' => 5, 'importe_facturado' => '800.00', 'created_at' => '2026-12-11 10:00:00'],
            ['id' => 2, 'empresa_id' => 5, 'comprobante_id' => 101, 'viaje_id' => 1, 'tramo_id' => 15, 'cliente_id' => 5, 'importe_facturado' => '900.00', 'created_at' => '2026-12-11 10:00:00'],
        ]);

        $this->reader = new CodeIgniterTramoFacturableReader($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testDevuelveLosTramosActivosDelViajeConSuEstado(): void
    {
        $tramos = $this->reader->tramosDeViaje(5, 1);

        self::assertSame([11, 12, 14, 15, 16, 17, 18, 19], array_keys($tramos));
        self::assertTrue($tramos[11]->puedeFacturar);
        self::assertNull($tramos[11]->motivoBloqueo);
        self::assertSame('1000.0000', $tramos[11]->fleteFacturacionArs);
        self::assertSame('ARS', $tramos[11]->moneda);
        self::assertSame('1.000000', $tramos[11]->cotizacion);
        self::assertSame('0.0000', $tramos[11]->fleteFacturacion);
        self::assertSame(9, $tramos[11]->viajeNumero);
    }

    public function testMapeaMonedaCotizacionYFleteDeFacturacionEnSuMoneda(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[19];

        self::assertSame('USD', $tramo->moneda);
        self::assertSame('DOL', $tramo->monedaArca());
        self::assertSame('1000.000000', $tramo->cotizacion);
        self::assertSame('5000.0000', $tramo->fleteFacturacion);
        self::assertSame('5000000.0000', $tramo->fleteFacturacionArs);
        self::assertTrue($tramo->puedeFacturar);
    }

    public function testUnTramoSinFechaDeFinEstaBloqueado(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[12];

        self::assertFalse($tramo->puedeFacturar);
        self::assertStringContainsString('no está cerrado', (string) $tramo->motivoBloqueo);
        self::assertNull($tramo->fechaFin);
    }

    public function testUnTramoAnuladoNoSeDevuelve(): void
    {
        self::assertArrayNotHasKey(13, $this->reader->tramosDeViaje(5, 1));
    }

    public function testUnTramoAutorizadoEstaBloqueadoConElNumeroDelComprobante(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[14];

        self::assertFalse($tramo->puedeFacturar);
        self::assertSame(100, $tramo->comprobanteId);
        self::assertSame('AUTORIZADO', $tramo->comprobanteEstado);
        self::assertSame('ref-14', $tramo->comprobanteReferencia);
        self::assertStringContainsString('Ya está facturado', (string) $tramo->motivoBloqueo);
        self::assertStringContainsString('00000042', (string) $tramo->motivoBloqueo);
    }

    public function testUnTramoPendienteEstaBloqueadoYLoDice(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[15];

        self::assertFalse($tramo->puedeFacturar);
        self::assertSame('PENDIENTE', $tramo->comprobanteEstado);
        self::assertStringContainsString('pendiente', (string) $tramo->motivoBloqueo);
    }

    public function testUnClienteSinDatosFiscalesBloqueaElTramo(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[16];

        self::assertFalse($tramo->puedeFacturar);
        self::assertStringContainsString('condición de IVA', (string) $tramo->motivoBloqueo);
    }

    public function testUnFleteCeroBloqueaElTramo(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[17];

        self::assertFalse($tramo->puedeFacturar);
        self::assertStringContainsString('flete de facturación en pesos', (string) $tramo->motivoBloqueo);
    }

    public function testUnTramoSinClienteEstaBloqueado(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 1)[18];

        self::assertFalse($tramo->puedeFacturar);
        self::assertStringContainsString('no tiene cliente', (string) $tramo->motivoBloqueo);
    }

    public function testUnViajeCanceladoNoEsFacturable(): void
    {
        $tramo = $this->reader->tramosDeViaje(5, 2)[30];

        self::assertFalse($tramo->puedeFacturar);
        self::assertStringContainsString('cancelado', (string) $tramo->motivoBloqueo);
    }

    public function testNoDevuelveTramosDeOtraEmpresa(): void
    {
        self::assertSame([], $this->reader->tramosDeViaje(6, 1));
        self::assertSame([], $this->reader->porIds(5, [21]));
    }

    public function testElFiltroDeSucursalSeRespeta(): void
    {
        self::assertSame([], $this->reader->tramosDeViaje(5, 1, [99]));
        self::assertCount(8, $this->reader->tramosDeViaje(5, 1, [10]));
    }

    public function testPorIdsDevuelveSoloLosDeLaEmpresa(): void
    {
        $tramos = $this->reader->porIds(5, [11, 14, 21]);

        self::assertSame([11, 14], array_keys($tramos));
    }

    public function testPorIdsConservaUnTramoAnuladoParaLaFichaHistorica(): void
    {
        $tramos = $this->reader->porIds(5, [13]);

        self::assertArrayHasKey(13, $tramos);
        self::assertSame('Mendoza', $tramos[13]->origen);
    }
}
