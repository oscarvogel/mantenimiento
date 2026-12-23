<?php

declare(strict_types=1);

use App\Infrastructure\Facturacion\CodeIgniterComprobanteRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Schema SQLite en memoria con los tipos reales de las migraciones de
 * `comprobantes_venta` y `comprobantes_venta_estados`: estado VARCHAR y
 * fechas DATETIME. Así el corte comparado como fecha no pasa en verde por
 * casualidad.
 */
final class CodeIgniterComprobanteRepositoryPendientesTest extends TestCase
{
    private BaseConnection $database;

    private int $referenciaSecuencia = 1;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La consulta de pendientes requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->crearTablas();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testSoloDevuelveComprobantesEnEstadoPendiente(): void
    {
        $pendiente = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($pendiente, 'PENDIENTE', '2026-12-11 09:40:00');

        $autorizado = $this->insertarComprobante(7, 'AUTORIZADO', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($autorizado, 'PENDIENTE', '2026-12-11 09:20:00');
        $this->insertarHistorial($autorizado, 'AUTORIZADO', '2026-12-11 09:30:00');

        $rechazado = $this->insertarComprobante(7, 'RECHAZADO', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($rechazado, 'PENDIENTE', '2026-12-11 09:10:00');

        $borrador = $this->insertarComprobante(7, 'BORRADOR', '2026-12-11 08:00:00', '2026-12-11 08:00:00');

        $resultado = $this->repositorio()->pendientesAnterioresA(new DateTimeImmutable('2026-12-11 09:50:00'));

        self::assertSame([
            ['empresa_id' => 7, 'comprobante_id' => $pendiente],
        ], $resultado);
        self::assertNotContains($borrador, array_column($resultado, 'comprobante_id'));
    }

    public function testElCorteEsEstricto(): void
    {
        $igualAlCorte = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:50:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($igualAlCorte, 'PENDIENTE', '2026-12-11 09:50:00');

        $anteriorAlCorte = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($anteriorAlCorte, 'PENDIENTE', '2026-12-11 09:49:59');

        $resultado = $this->repositorio()->pendientesAnterioresA(new DateTimeImmutable('2026-12-11 09:50:00'));

        self::assertSame([
            ['empresa_id' => 7, 'comprobante_id' => $anteriorAlCorte],
        ], $resultado);
    }

    public function testUsaLaUltimaTransicionAPendienteDelHistorial(): void
    {
        $primeraVieja = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($primeraVieja, 'PENDIENTE', '2026-12-11 09:10:00');
        $this->insertarHistorial($primeraVieja, 'PENDIENTE', '2026-12-11 09:55:00');

        $ultimaVieja = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($ultimaVieja, 'PENDIENTE', '2026-12-11 09:55:00');
        $this->insertarHistorial($ultimaVieja, 'PENDIENTE', '2026-12-11 09:40:00');

        $vieja = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:55:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($vieja, 'PENDIENTE', '2026-12-11 09:40:00');

        $resultado = $this->repositorio()->pendientesAnterioresA(new DateTimeImmutable('2026-12-11 09:50:00'));

        self::assertSame([
            ['empresa_id' => 7, 'comprobante_id' => $vieja],
        ], $resultado);
    }

    public function testSinHistorialPendienteUsaUpdatedAtYCaeACreatedAt(): void
    {
        $updatedViejo = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:40:00', '2026-12-11 09:00:00');

        $updatedNuevo = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:55:00', '2026-12-11 09:00:00');

        $createdViejo = $this->insertarComprobante(7, 'PENDIENTE', null, '2026-12-11 09:40:00');

        $createdNuevo = $this->insertarComprobante(7, 'PENDIENTE', null, '2026-12-11 09:55:00');

        $soloHistorialNoPendiente = $this->insertarComprobante(8, 'PENDIENTE', '2026-12-11 09:45:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($soloHistorialNoPendiente, 'BORRADOR', '2026-12-11 08:00:00');

        $resultado = $this->repositorio()->pendientesAnterioresA(new DateTimeImmutable('2026-12-11 09:50:00'));
        $ids = array_column($resultado, 'comprobante_id');

        self::assertContains($updatedViejo, $ids);
        self::assertNotContains($updatedNuevo, $ids);
        self::assertContains($createdViejo, $ids);
        self::assertNotContains($createdNuevo, $ids);
        self::assertContains($soloHistorialNoPendiente, $ids);
    }

    public function testOrdenaPorEmpresaYComprobanteYFiltraPorEmpresa(): void
    {
        $empresaOchoPrimero = $this->insertarComprobante(8, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($empresaOchoPrimero, 'PENDIENTE', '2026-12-11 09:20:00');

        $empresaSietePrimero = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($empresaSietePrimero, 'PENDIENTE', '2026-12-11 09:20:00');

        $empresaSieteSegundo = $this->insertarComprobante(7, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($empresaSieteSegundo, 'PENDIENTE', '2026-12-11 09:20:00');

        $empresaOchoSegundo = $this->insertarComprobante(8, 'PENDIENTE', '2026-12-11 09:00:00', '2026-12-11 09:00:00');
        $this->insertarHistorial($empresaOchoSegundo, 'PENDIENTE', '2026-12-11 09:20:00');

        $corte = new DateTimeImmutable('2026-12-11 09:50:00');

        self::assertSame([
            ['empresa_id' => 7, 'comprobante_id' => $empresaSietePrimero],
            ['empresa_id' => 7, 'comprobante_id' => $empresaSieteSegundo],
            ['empresa_id' => 8, 'comprobante_id' => $empresaOchoPrimero],
            ['empresa_id' => 8, 'comprobante_id' => $empresaOchoSegundo],
        ], $this->repositorio()->pendientesAnterioresA($corte));

        self::assertSame([
            ['empresa_id' => 7, 'comprobante_id' => $empresaSietePrimero],
            ['empresa_id' => 7, 'comprobante_id' => $empresaSieteSegundo],
        ], $this->repositorio()->pendientesAnterioresA($corte, 7));

        self::assertSame([], $this->repositorio()->pendientesAnterioresA($corte, 99));
    }

    private function repositorio(): CodeIgniterComprobanteRepository
    {
        return new CodeIgniterComprobanteRepository($this->database);
    }

    private function insertarComprobante(
        int $empresaId,
        string $estado,
        ?string $updatedAt,
        ?string $createdAt,
    ): int {
        $this->database->table('comprobantes_venta')->insert([
            'empresa_id' => $empresaId,
            'cliente_id' => 5,
            'tipo_comprobante' => 6,
            'punto_venta' => 1,
            'numero' => null,
            'external_reference' => 'ref-' . $this->referenciaSecuencia++,
            'fecha' => '2026-12-11',
            'concepto' => 1,
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'imp_total' => '0.00',
            'imp_neto' => '0.00',
            'imp_iva' => '0.00',
            'imp_trib' => '0.00',
            'imp_tot_conc' => '0.00',
            'imp_op_ex' => '0.00',
            'estado' => $estado,
            'cae' => null,
            'cae_vencimiento' => null,
            'observaciones' => null,
            'anulado' => 0,
            'anulacion_motivo' => null,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ]);

        return (int) $this->database->insertID();
    }

    private function insertarHistorial(int $comprobanteId, string $estado, string $fecha): void
    {
        $this->database->table('comprobantes_venta_estados')->insert([
            'comprobante_id' => $comprobanteId,
            'estado' => $estado,
            'fecha' => $fecha,
            'codigo' => null,
            'detalle' => null,
        ]);
    }

    private function crearTablas(): void
    {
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
            . 'created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_estados ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, comprobante_id INTEGER NOT NULL,'
            . 'estado VARCHAR(20) NOT NULL, fecha DATETIME NOT NULL, codigo VARCHAR(20) NULL, detalle TEXT NULL)'
        );
    }
}
