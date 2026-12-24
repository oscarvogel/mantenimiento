<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Facturacion;

use App\Application\Facturacion\TramoFacturable;
use App\Infrastructure\Facturacion\CodeIgniterComprobanteViajeRepository;
use App\Infrastructure\Facturacion\CodeIgniterEstadoFacturacionDeViaje;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DomainException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CodeIgniterComprobanteViajeRepositoryTest extends TestCase
{
    private BaseConnection $database;
    private CodeIgniterComprobanteViajeRepository $repository;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del vínculo de tramos requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL)');
        $this->database->query(
            'CREATE TABLE comprobantes_venta (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, numero INTEGER NULL,
                estado VARCHAR(20) NOT NULL, cae VARCHAR(20) NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_viajes (
                id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL,
                comprobante_id INTEGER NOT NULL, viaje_id INTEGER NOT NULL, tramo_id INTEGER NOT NULL,
                cliente_id INTEGER NOT NULL, importe_facturado DECIMAL(18,2) NOT NULL, created_at DATETIME NULL
            )'
        );
        $this->database->query('CREATE UNIQUE INDEX uq_comprobantes_venta_viajes_tramo ON comprobantes_venta_viajes (empresa_id, tramo_id)');

        $this->database->table('empresas')->insertBatch([
            ['id' => 5, 'razon_social' => 'TSA'],
            ['id' => 6, 'razon_social' => 'Otra'],
        ]);
        $this->database->table('comprobantes_venta')->insertBatch([
            ['id' => 100, 'empresa_id' => 5, 'numero' => 42, 'estado' => 'AUTORIZADO', 'cae' => '74123456789012'],
            ['id' => 101, 'empresa_id' => 5, 'numero' => null, 'estado' => 'PENDIENTE', 'cae' => null],
            ['id' => 200, 'empresa_id' => 6, 'numero' => 7, 'estado' => 'AUTORIZADO', 'cae' => '74000000000007'],
        ]);

        $this->repository = new CodeIgniterComprobanteViajeRepository($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testVinculaCadaTramoConSuFleteNeto(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11), $this->tramo(12, orden: 2)], 'PES');

        $rows = $this->database->table('comprobantes_venta_viajes')
            ->where('comprobante_id', 100)
            ->orderBy('tramo_id', 'ASC')
            ->get()->getResultArray();
        self::assertCount(2, $rows);
        self::assertSame('1000.00', number_format((float) $rows[0]['importe_facturado'], 2, '.', ''));
        self::assertSame('500.50', number_format((float) $rows[1]['importe_facturado'], 2, '.', ''));
    }

    public function testVinculaUnTramoEnDolaresConSuNetoEnDolares(): void
    {
        $tramo = $this->tramo(
            11,
            moneda: 'USD',
            cotizacion: '1000.000000',
            fleteFacturacion: '5000.0000',
            fleteFacturacionArs: '5000000.0000',
        );

        $this->repository->vincular(5, 100, [$tramo], 'DOL');

        $row = $this->database->table('comprobantes_venta_viajes')
            ->where('comprobante_id', 100)
            ->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame('5000.00', number_format((float) $row['importe_facturado'], 2, '.', ''));
    }

    public function testVincularElMismoComprobanteEsIdempotente(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');

        self::assertSame(1, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testNoVinculaElMismoTramoADosComprobantes(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');

        try {
            $this->repository->vincular(5, 101, [$this->tramo(11)], 'PES');
            self::fail('Un tramo no se factura dos veces.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ya se está facturando en otro comprobante', $exception->getMessage());
            self::assertSame(1, $this->database->table('comprobantes_venta_viajes')->countAllResults());
        }
    }

    public function testDosEmpresasPuedenTenerElMismoIdDeTramo(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');
        $this->repository->vincular(6, 200, [$this->tramo(11, clienteId: 9)], 'PES');

        self::assertSame(2, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testLiberarDevuelveLosTramosYEsIdempotente(): void
    {
        $this->repository->vincular(5, 101, [$this->tramo(11), $this->tramo(12, orden: 2)], 'PES');

        self::assertSame(2, $this->repository->liberarPorComprobante(5, 101));
        self::assertSame(0, $this->repository->liberarPorComprobante(5, 101));
        self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
    }

    public function testEstadoPorTramosDevuelveNumeroYEstado(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');

        $estados = $this->repository->estadoPorTramos(5, [11, 12]);

        self::assertSame([11], array_keys($estados));
        self::assertSame(100, $estados[11]->comprobanteId);
        self::assertSame(42, $estados[11]->numero);
        self::assertSame('00000042', $estados[11]->numeroVisible);
        self::assertSame('AUTORIZADO', $estados[11]->estado);
        self::assertSame('74123456789012', $estados[11]->cae);
    }

    public function testSiElIndiceUnicoFallaLanzaDomainExceptionClara(): void
    {
        $this->database->query(
            "CREATE TRIGGER falla_unicidad BEFORE INSERT ON comprobantes_venta_viajes "
            . "BEGIN SELECT RAISE(ABORT, 'UNIQUE constraint failed: comprobantes_venta_viajes.empresa_id, comprobantes_venta_viajes.tramo_id'); END"
        );

        $this->database->transBegin();
        try {
            $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');
            self::fail('La violación de unicidad debe explicarse como DomainException.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ya se está facturando en otro comprobante', $exception->getMessage());
            self::assertSame(0, $this->database->table('comprobantes_venta_viajes')->countAllResults());
        } finally {
            $this->database->transRollback();
            $this->database->resetTransStatus();
        }
    }

    public function testOtroErrorDelInsertSigueSiendoRuntimeException(): void
    {
        $this->database->query(
            "CREATE TRIGGER falla_generica BEFORE INSERT ON comprobantes_venta_viajes "
            . "BEGIN SELECT RAISE(ABORT, 'Error de disco simulado'); END"
        );

        $this->database->transBegin();
        try {
            $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');
            self::fail('Un error que no es de unicidad no debe presentarse como vínculo duplicado.');
        } catch (RuntimeException $exception) {
            self::assertNotInstanceOf(DomainException::class, $exception);
            self::assertSame('No se pudo vincular el tramo a la factura.', $exception->getMessage());
        } finally {
            $this->database->transRollback();
            $this->database->resetTransStatus();
        }
    }

    public function testEstadoPorTramosNoCruzaDeEmpresa(): void
    {
        $this->repository->vincular(6, 200, [$this->tramo(11)], 'PES');

        self::assertSame([], $this->repository->estadoPorTramos(5, [11]));
    }

    public function testPorComprobanteListaLosVinculos(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11), $this->tramo(12, orden: 2)], 'PES');

        $links = $this->repository->porComprobante(5, 100);

        self::assertCount(2, $links);
        self::assertSame(11, $links[0]['tramo_id']);
        self::assertSame(1, $links[0]['viaje_id']);
        self::assertSame(5, $links[0]['cliente_id']);
        self::assertSame('1000.00', number_format((float) $links[0]['importe_facturado'], 2, '.', ''));
    }

    public function testElResumenPorViajeCuentaAutorizadosYPendientes(): void
    {
        $this->repository->vincular(5, 100, [$this->tramo(11)], 'PES');
        $this->repository->vincular(5, 101, [$this->tramo(12, orden: 2)], 'PES');

        $estado = new CodeIgniterEstadoFacturacionDeViaje($this->database, $this->repository);
        $resumen = $estado->resumenPorViajes(5, [1, 2]);

        self::assertSame(['autorizados' => 1, 'pendientes' => 1], $resumen[1]);
        self::assertArrayNotHasKey(2, $resumen);
        self::assertSame([], $estado->resumenPorViajes(6, [1]));
    }

    private function tramo(
        int $id,
        int $orden = 1,
        int $clienteId = 5,
        string $moneda = 'ARS',
        string $cotizacion = '1.000000',
        ?string $fleteFacturacion = null,
        ?string $fleteFacturacionArs = null,
    ): TramoFacturable {
        $ars = $fleteFacturacionArs ?? ($orden === 1 ? '1000.0000' : '500.5000');

        return new TramoFacturable(
            tramoId: $id,
            viajeId: 1,
            viajeNumero: 9,
            viajeEstado: 'EN_CURSO',
            orden: $orden,
            origen: 'Rosario',
            destino: 'Córdoba',
            fechaFin: '2026-12-11',
            clienteId: $clienteId,
            clienteNombre: 'Cliente Sur',
            documento: '30712345678',
            documentoTipo: 80,
            condicionIvaId: 1,
            fleteFacturacionArs: $ars,
            moneda: $moneda,
            cotizacion: $cotizacion,
            fleteFacturacion: $fleteFacturacion ?? $ars,
            puedeFacturar: true,
            motivoBloqueo: null,
        );
    }
}
