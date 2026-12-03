<?php

declare(strict_types=1);

use App\Database\Migrations\CreateTripSettlementPayments;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CreateTripSettlementPaymentsMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La regresión de la migración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        $this->database->query('CREATE TABLE viajes_operativos (id INTEGER PRIMARY KEY, empresa_id INTEGER)');
        $this->database->query('CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER)');
        $this->database->query('CREATE TABLE viajes_medios_pago (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY AUTOINCREMENT, clave TEXT UNIQUE, descripcion TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE rol_permisos (id INTEGER PRIMARY KEY AUTOINCREMENT, rol_id INTEGER, permiso_id INTEGER, created_at TEXT NULL)');

        require_once APPPATH . 'Database/Migrations/2026-12-03-100000_CreateTripSettlementPayments.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCreatesThePaymentTableAndGrantsThePermissionToTripOperators(): void
    {
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Administrador'],
            ['id' => 2, 'nombre' => 'Responsable de mantenimiento'],
            ['id' => 3, 'nombre' => 'Gerencial'],
        ]);
        $this->database->table('permisos')->insert(['id' => 1, 'clave' => 'viajes.operar', 'descripcion' => 'Operar viajes']);
        $this->database->table('rol_permisos')->insert(['rol_id' => 2, 'permiso_id' => 1]);

        $migration = new CreateTripSettlementPayments(Database::forge($this->database));
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('viaje_operativo_liquidaciones'));
        self::assertTrue($this->database->fieldExists('total_ars', 'viaje_operativo_liquidaciones'));
        self::assertTrue($this->database->fieldExists('anulado_at', 'viaje_operativo_liquidaciones'));
        $permission = $this->database->table('permisos')->where('clave', 'viajes.liquidar')->get()->getRowArray();
        self::assertNotNull($permission);
        $roles = array_map(
            static fn (array $row): int => (int) $row['rol_id'],
            $this->database->table('rol_permisos')->where('permiso_id', (int) $permission['id'])->orderBy('rol_id')->get()->getResultArray(),
        );
        self::assertSame([1, 2], $roles, 'Administración y quienes operan viajes; Gerencial no paga.');
    }

    public function testDownRemovesTheEmptyCircuit(): void
    {
        $migration = new CreateTripSettlementPayments(Database::forge($this->database));
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        self::assertFalse($this->database->tableExists('viaje_operativo_liquidaciones'));
        self::assertNull($this->database->table('permisos')->where('clave', 'viajes.liquidar')->get()->getRowArray());
    }

    public function testDownRefusesToLoseRegisteredPayments(): void
    {
        $migration = new CreateTripSettlementPayments(Database::forge($this->database));
        $migration->up();
        $this->database->table('viaje_operativo_liquidaciones')->insert([
            'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 1, 'empleado_id' => 9,
            'fecha_pago' => '2026-12-03 10:00:00', 'pagado_por' => 1,
        ]);

        $this->expectException(RuntimeException::class);
        $migration->down();
    }
}
