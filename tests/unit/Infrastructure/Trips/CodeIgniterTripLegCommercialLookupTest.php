<?php

declare(strict_types=1);

use App\Infrastructure\Trips\CodeIgniterTripLegCommercialLookup;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterTripLegCommercialLookupTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La lectura de tramos requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE viaje_operativo_tramos (
            id INTEGER PRIMARY KEY AUTOINCREMENT, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER,
            orden INTEGER, cliente_id INTEGER NULL, localidad_origen_id INTEGER NULL, localidad_destino_id INTEGER NULL,
            origen TEXT, destino TEXT, moneda TEXT, cotizacion REAL, flete_facturacion REAL NULL,
            fecha_inicio TEXT NULL, fecha_fin TEXT NULL, anulado_at TEXT NULL
        )');

        $this->row(['viaje_id' => 55, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3,
            'localidad_origen_id' => 101, 'localidad_destino_id' => 202,
            'origen' => 'Rosario', 'destino' => 'Córdoba', 'moneda' => 'USD', 'cotizacion' => 1250.0,
            'flete_facturacion' => 4700.0, 'fecha_inicio' => '2026-11-02', 'fecha_fin' => '2026-11-04']);
        $this->row(['viaje_id' => 55, 'empresa_id' => 5, 'orden' => 2, 'origen' => 'Córdoba', 'destino' => 'Rosario',
            'moneda' => 'ARS', 'cotizacion' => 1.0, 'anulado_at' => '2026-11-05 10:00:00']);
        $this->row(['viaje_id' => 55, 'empresa_id' => 5, 'orden' => 3, 'cliente_id' => null,
            'origen' => 'Rosario', 'destino' => 'Córdoba', 'moneda' => 'ARS', 'cotizacion' => 1.0,
            'flete_facturacion' => null, 'fecha_inicio' => null, 'fecha_fin' => null]);
        $this->row(['viaje_id' => 55, 'empresa_id' => 6, 'orden' => 1, 'origen' => 'Otra empresa', 'destino' => 'Destino',
            'moneda' => 'ARS', 'cotizacion' => 1.0]);
        $this->row(['viaje_id' => 56, 'empresa_id' => 5, 'orden' => 1, 'origen' => 'Otro viaje', 'destino' => 'Destino',
            'moneda' => 'ARS', 'cotizacion' => 1.0]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testReadsTheStoredCommercialValuesOfTheLeg(): void
    {
        $lookup = new CodeIgniterTripLegCommercialLookup($this->database);

        $leg = $lookup->find(5, 55, 1);

        self::assertNotNull($leg);
        self::assertSame(3, $leg->customerId);
        self::assertSame('Rosario', $leg->origin);
        self::assertSame('Córdoba', $leg->destination);
        self::assertSame(101, $leg->originLocalityId);
        self::assertSame(202, $leg->destinationLocalityId);
        self::assertSame('2026-11-02', $leg->startDate?->format('Y-m-d'));
        self::assertSame('2026-11-04', $leg->endDate?->format('Y-m-d'));
        self::assertSame('USD', $leg->currency);
        self::assertSame(1250.0, $leg->exchangeRate);
        self::assertSame(4700.0, $leg->invoiceAmount);
    }

    public function testTreatsMissingValuesAsNullNotZero(): void
    {
        $lookup = new CodeIgniterTripLegCommercialLookup($this->database);

        $leg = $lookup->find(5, 55, 3);

        self::assertNotNull($leg);
        self::assertNull($leg->customerId);
        self::assertNull($leg->invoiceAmount);
        self::assertNull($leg->startDate);
        self::assertNull($leg->endDate);
    }

    public function testExcludesAnnulledLegs(): void
    {
        $lookup = new CodeIgniterTripLegCommercialLookup($this->database);

        self::assertNull($lookup->find(5, 55, 2));
        self::assertSame([1, 3], $lookup->activeLegIds(5, 55));
    }

    public function testIsolatesByCompanyAndTrip(): void
    {
        $lookup = new CodeIgniterTripLegCommercialLookup($this->database);

        self::assertNull($lookup->find(6, 55, 1));
        self::assertNull($lookup->find(5, 56, 1));
        self::assertSame([4], $lookup->activeLegIds(6, 55));
        self::assertSame([5], $lookup->activeLegIds(5, 56));
        self::assertSame([], $lookup->activeLegIds(9, 55));
    }

    /** @param array<string,mixed> $values */
    private function row(array $values): void
    {
        $this->database->table('viaje_operativo_tramos')->insert($values);
    }
}
