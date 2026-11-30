<?php

declare(strict_types=1);

use App\Database\Migrations\AddDestinationToOperationalTripFuel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El destino del combustible separa lo que cargó el camión del gasoil de la
 * cámara fría. Las cargas históricas tienen que quedar como `TRACTOR`: el
 * circuito anterior no distinguía y no se puede reinterpretar en silencio.
 */
final class AddDestinationToOperationalTripFuelMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La migración del destino requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE viaje_operativo_combustible (
            id INTEGER PRIMARY KEY, empresa_id INTEGER, viaje_id INTEGER, litros DECIMAL(14,2)
        )');
        $this->database->table('viaje_operativo_combustible')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'viaje_id' => 10, 'litros' => 300.0],
            ['id' => 2, 'empresa_id' => 5, 'viaje_id' => 10, 'litros' => 100.0],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-11-30-100000_AddDestinationToOperationalTripFuel.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAddsDestinationAndHistoricalLoadsStayAsTractor(): void
    {
        $this->migration()->up();
        $this->database->resetDataCache();

        self::assertContains('destino', $this->database->getFieldNames('viaje_operativo_combustible'));

        $rows = $this->database->table('viaje_operativo_combustible')->orderBy('id')->get()->getResultArray();
        self::assertSame(['TRACTOR', 'TRACTOR'], array_column($rows, 'destino'));
    }

    public function testDownRefusesWhileThereAreChamberLoads(): void
    {
        $migration = $this->migration();
        $migration->up();
        $this->database->table('viaje_operativo_combustible')->insert([
            'id' => 3, 'empresa_id' => 5, 'viaje_id' => 10, 'litros' => 80.0, 'destino' => 'CAMARA_FRIA',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cámara fría');

        $migration->down();
    }

    public function testDownDropsTheColumnWhenThereAreNoChamberLoads(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertNotContains('destino', $this->database->getFieldNames('viaje_operativo_combustible'));
    }

    private function migration(): AddDestinationToOperationalTripFuel
    {
        return new AddDestinationToOperationalTripFuel(Database::forge($this->database));
    }
}
