<?php

declare(strict_types=1);

use App\Infrastructure\Expirations\CodeIgniterDriverExpirationDigestReader;
use App\Infrastructure\Notifications\CodeIgniterDriverNotificationEligibilityReader;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class DriverExpirationDigestReaderTest extends TestCase
{
    private BaseConnection $db;

    private CodeIgniterDriverExpirationDigestReader $reader;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del lector del digest requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seed();
        $this->reader = new CodeIgniterDriverExpirationDigestReader(
            $this->db,
            new CodeIgniterDriverNotificationEligibilityReader($this->db),
        );
    }

    public function testItemsIncludeMilestonesAndOverdueAndExcludeOthersAndPending(): void
    {
        $items = $this->reader->itemsForDriver(5, 55, new DateTimeImmutable('2026-11-27'));

        $ids = array_column($items, 'expiration_id');
        self::assertContains(1, $ids, 'hito 15 días');
        self::assertContains(3, $ids, 'vencido');
        self::assertNotContains(2, $ids, '6 días no es hito');
        self::assertNotContains(4, $ids, 'con regularización PENDIENTE');
        // Vencidos primero.
        self::assertSame(3, $ids[0]);
        self::assertSame('2026-11-20', $items[0]['expires_at']->format('Y-m-d'));
    }

    public function testDriverAssignmentCheckFollowsTheAssignmentWindow(): void
    {
        self::assertTrue($this->reader->driverIsAssignedToEquipment(5, 55, 10, new DateTimeImmutable('2026-11-27')));
        self::assertFalse($this->reader->driverIsAssignedToEquipment(5, 55, 11, new DateTimeImmutable('2026-11-27')));

        $this->db->table('employee_equipment_assignments')->where('id', 1)->update(['fecha_hasta' => '2026-11-26']);
        self::assertFalse($this->reader->driverIsAssignedToEquipment(5, 55, 10, new DateTimeImmutable('2026-11-27')));
        self::assertSame([], $this->reader->itemsForDriver(5, 55, new DateTimeImmutable('2026-11-27')));
    }

    private function createSchema(): void
    {
        $statements = <<<'SQL'
            CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT, nombre_fantasia TEXT,
                estado INTEGER, deleted_at TEXT NULL, notificaciones_whatsapp_habilitadas INTEGER,
                whatsapp_instance_id TEXT NULL);
            CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                apellido TEXT, telefono TEXT NULL, activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, controla_km INTEGER);
            CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, tipo_equipo_id INTEGER,
                codigo TEXT, patente TEXT NULL, estado TEXT, deleted_at TEXT NULL);
            CREATE TABLE employee_equipment_assignments (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                empleado_id INTEGER, equipo_id INTEGER, rol TEXT, fecha_desde TEXT, fecha_hasta TEXT NULL);
            CREATE TABLE tipos_vencimiento (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                dias_aviso_previo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE vencimientos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL,
                equipo_id INTEGER, tipo_vencimiento_id INTEGER, fecha_vencimiento TEXT, sujeto_tipo TEXT,
                activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE vencimiento_regularizaciones (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                vencimiento_id INTEGER, estado TEXT);
            SQL;

        foreach (array_filter(array_map('trim', explode(';', $statements))) as $statement) {
            $this->db->query($statement);
        }
    }

    private function seed(): void
    {
        $this->db->table('empresas')->insert([
            'id' => 5, 'razon_social' => 'Transportes SA', 'nombre_fantasia' => 'TSA',
            'estado' => 1, 'deleted_at' => null, 'notificaciones_whatsapp_habilitadas' => 1,
            'whatsapp_instance_id' => 'inst-5',
        ]);
        $this->db->table('empleados')->insert([
            'id' => 55, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez',
            'telefono' => '5493514449999', 'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('tipos_equipo')->insert(['id' => 1, 'controla_km' => 1]);
        $this->db->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 5, 'tipo_equipo_id' => 1, 'codigo' => 'CAM-01',
            'patente' => 'HWW968', 'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->db->table('employee_equipment_assignments')->insert([
            'id' => 1, 'empresa_id' => 5, 'empleado_id' => 55, 'equipo_id' => 10,
            'rol' => 'CHOFER', 'fecha_desde' => '2026-01-01', 'fecha_hasta' => null,
        ]);
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 5, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30, 'deleted_at' => null,
        ]);
        foreach ([
            [1, '2026-12-12', 1],
            [2, '2026-12-03', 1],
            [3, '2026-11-20', 1],
            [4, '2026-12-12', 1],
        ] as [$id, $fecha, $activo]) {
            $this->db->table('vencimientos')->insert([
                'id' => $id, 'empresa_id' => 5, 'sucursal_id' => 3, 'equipo_id' => 10,
                'tipo_vencimiento_id' => 1, 'fecha_vencimiento' => $fecha,
                'sujeto_tipo' => 'EQUIPO', 'activo' => $activo, 'deleted_at' => null,
            ]);
        }
        $this->db->table('vencimiento_regularizaciones')->insert([
            'id' => 1, 'empresa_id' => 5, 'vencimiento_id' => 4, 'estado' => 'PENDIENTE',
        ]);
    }
}
