<?php

declare(strict_types=1);

use App\Domain\Trips\TripSettlementPayment;
use App\Infrastructure\Trips\CodeIgniterTripSettlementPaymentRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterTripSettlementPaymentRepositoryTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La persistencia del pago de liquidación requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE viajes_medios_pago (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE viaje_operativo_liquidaciones (
            id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, sucursal_id INTEGER, viaje_id INTEGER,
            empleado_id INTEGER, fecha_pago TEXT, comision_ars REAL DEFAULT 0, otros_haberes_ars REAL DEFAULT 0,
            gastos_chofer_ars REAL DEFAULT 0, anticipos_ars REAL DEFAULT 0, caja_ars REAL DEFAULT 0,
            total_ars REAL DEFAULT 0, medio_pago_id INTEGER NULL, comprobante TEXT NULL, observaciones TEXT NULL,
            pagado_por INTEGER, created_at TEXT NULL, updated_at TEXT NULL, anulado_at TEXT NULL,
            anulado_por INTEGER NULL, motivo_anulacion TEXT NULL
        )');
        $this->database->table('usuarios')->insert(['id' => 1, 'nombre' => 'Administración']);
        $this->database->table('viajes_medios_pago')->insert(['id' => 3, 'empresa_id' => 5, 'nombre' => 'Transferencia', 'activo' => 1]);
    }

    public function testStoresAndReadsTheActivePaymentWithItsBreakdown(): void
    {
        $repository = new CodeIgniterTripSettlementPaymentRepository($this->database);
        $payment = new TripSettlementPayment(
            9,
            new DateTimeImmutable('2026-12-03'),
            714_000.0,
            20_000.0,
            15_000.0,
            10_000.0,
            65_000.0,
            3,
            'R-1',
            'Pagado en mano',
        );

        $id = $repository->add(55, 5, 10, $payment, 1);
        $row = $repository->activeForTrip(5, 55);

        self::assertSame($id, $row['id']);
        self::assertSame(9, $row['empleado_id']);
        self::assertSame(714_000.0, $row['comision_ars']);
        self::assertSame(20_000.0, $row['otros_haberes_ars']);
        self::assertSame(15_000.0, $row['gastos_chofer_ars']);
        self::assertSame(10_000.0, $row['anticipos_ars']);
        self::assertSame(65_000.0, $row['caja_ars']);
        self::assertSame(674_000.0, $row['total_ars']);
        self::assertSame('Transferencia', $row['medio_pago']);
        self::assertSame('Administración', $row['pagado_por_nombre']);
        self::assertSame('R-1', $row['comprobante']);
    }

    public function testVoidKeepsTheRecordAndClearsTheActivePayment(): void
    {
        $repository = new CodeIgniterTripSettlementPaymentRepository($this->database);
        $id = $repository->add(55, 5, 10, $this->payment(), 1);

        self::assertTrue($repository->void($id, 5, 1, 'Se marcó por error'));
        self::assertNull($repository->activeForTrip(5, 55));
        self::assertSame(1, $this->database->table('viaje_operativo_liquidaciones')->countAllResults());
        $row = $this->database->table('viaje_operativo_liquidaciones')->where('id', $id)->get()->getRowArray();
        self::assertSame('Se marcó por error', $row['motivo_anulacion']);
        self::assertNotNull($row['anulado_at']);
    }

    public function testAnotherCompanyCannotSeeThePayment(): void
    {
        $repository = new CodeIgniterTripSettlementPaymentRepository($this->database);
        $repository->add(55, 5, 10, $this->payment(), 1);

        self::assertNull($repository->activeForTrip(6, 55));
    }

    private function payment(): TripSettlementPayment
    {
        return new TripSettlementPayment(
            9,
            new DateTimeImmutable('2026-12-03'),
            714_000.0,
            20_000.0,
            15_000.0,
            10_000.0,
            65_000.0,
        );
    }
}
