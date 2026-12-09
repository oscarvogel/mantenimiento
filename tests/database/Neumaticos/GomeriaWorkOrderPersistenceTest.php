<?php

declare(strict_types=1);

namespace Tests\Database\Neumaticos;

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\LaunchGomeriaOrderCommand;
use App\Application\WorkOrders\OpenGomeriaWorkOrder;
use App\Application\WorkOrders\Port\Clock;
use App\Application\WorkOrders\Port\WorkOrderNumberGenerator;
use App\Database\Migrations\CreateOrdenNeumaticos;
use App\Database\Migrations\SeedTipoServicioGomeria;
use App\Domain\WorkOrders\WorkOrderNumber;
use App\Infrastructure\Neumaticos\CodeIgniterGomeriaOrderLauncher;
use App\Infrastructure\WorkOrders\CodeIgniterNeumaticGomeriaOrderHistory;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderEquipmentDirectory;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderNeumaticLinks;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderRepository;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderServiceTypes;
use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderTransaction;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * Adaptadores reales del vínculo OT-neumático, del catálogo de servicios y del
 * launcher de gomería contra las migraciones reales.
 *
 * El esquema SQLite replica los tipos de las migraciones: la orden guarda
 * `diagnostico` como TEXT y `km_ingreso` como BIGINT, igual que producción; un
 * tipo divergente haría pasar en verde una consulta que en MySQL fallaría.
 */
final class GomeriaWorkOrderPersistenceTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La persistencia de gomería requiere sqlite3.');
        }

        foreach ([
            '2026-12-09-100000_CreateOrdenNeumaticos',
            '2026-12-09-100100_SeedTipoServicioGomeria',
        ] as $migration) {
            require_once APPPATH . 'Database/Migrations/' . $migration . '.php';
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true, 'foreignKeys' => true,
        ], false);
        $this->buildParents();
        $this->buildWorkOrderTables();

        $forge = Database::forge($this->database);
        (new CreateOrdenNeumaticos($forge))->up();
        (new SeedTipoServicioGomeria($forge))->up();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testTheSeedLeavesAnActiveGlobalGomeriaServiceType(): void
    {
        $row = $this->database->table('tipos_servicio')->where('codigo', 'GOMERIA')->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('Gomería', $row['nombre']);
        self::assertSame(1, (int) $row['activo']);
        self::assertNull($row['empresa_id']);
        self::assertSame((int) $row['id'], $this->serviceTypes()->activeIdByCode(7, 'GOMERIA'));
    }

    public function testTheSeedIsIdempotent(): void
    {
        (new SeedTipoServicioGomeria(Database::forge($this->database)))->up();

        self::assertSame(1, $this->database->table('tipos_servicio')->where('codigo', 'GOMERIA')->countAllResults());
    }

    public function testTheLauncherOpensAnIssuedGomeriaOrderAndLinksTheTire(): void
    {
        $result = $this->launcher()->launch($this->operator(), $this->command());

        self::assertGreaterThan(0, $result->id);
        self::assertSame('OT-2026-000001', $result->number);

        $order = $this->database->table('ordenes_trabajo')->where('id', $result->id)->get()->getRowArray();
        self::assertNotNull($order);
        self::assertSame('GOMERIA', $order['origen']);
        self::assertSame('EMITIDA', $order['estado']);
        self::assertSame('MEDIA', $order['prioridad']);
        self::assertSame(7, (int) $order['empresa_id']);
        self::assertSame(1, (int) $order['sucursal_id']);
        self::assertSame(10, (int) $order['equipo_id']);
        self::assertSame(150_000, (int) $order['km_ingreso']);
        self::assertSame('Pinchadura en ruta', $order['diagnostico']);
        self::assertSame($this->serviceTypes()->activeIdByCode(7, 'GOMERIA'), (int) $order['tipo_servicio_id']);
        self::assertNull($order['plan_id']);
        self::assertNull($order['aviso_plan_id']);

        $links = $this->database->table('orden_neumaticos')->where('orden_id', $result->id)->get()->getResultArray();
        self::assertCount(1, $links);
        self::assertSame(7, (int) $links[0]['empresa_id']);
        self::assertSame(44, (int) $links[0]['neumatico_id']);
        self::assertSame('Pinchadura en ruta', $links[0]['motivo']);
        self::assertSame(12, (int) $links[0]['created_by']);

        $history = $this->database->table('orden_estado_historial')
            ->where('orden_id', $result->id)->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertCount(2, $history);
        self::assertNull($history[0]['estado_anterior']);
        self::assertSame('BORRADOR', $history[0]['estado_nuevo']);
        self::assertSame('BORRADOR', $history[1]['estado_anterior']);
        self::assertSame('EMITIDA', $history[1]['estado_nuevo']);
    }

    public function testTheTireHistoryListsOnlyItsOwnCompanyOrders(): void
    {
        $result = $this->launcher()->launch($this->operator(), $this->command());
        $history = new CodeIgniterNeumaticGomeriaOrderHistory($this->database);

        $orders = $history->forNeumatic(7, 44);
        self::assertCount(1, $orders);
        self::assertSame($result->id, $orders[0]['id']);
        self::assertSame($result->number, $orders[0]['number']);
        self::assertSame('EMITIDA', $orders[0]['status']);
        self::assertSame('2026-12-09 10:00:00', $orders[0]['openedAt']);

        self::assertSame([], $history->forNeumatic(8, 44));
        self::assertSame([], $history->forNeumatic(7, 45));
    }

    public function testWithoutTheActiveServiceTypeNoOrderOrLinkIsWritten(): void
    {
        $this->database->table('tipos_servicio')->where('codigo', 'GOMERIA')->update(['activo' => 0]);

        try {
            $this->launcher()->launch($this->operator(), $this->command());
            self::fail('Se abrió una orden de gomería sin el tipo de servicio activo.');
        } catch (DomainException $exception) {
            self::assertSame('Falta el tipo de servicio Gomería en el catálogo.', $exception->getMessage());
        }

        self::assertSame(0, $this->database->table('ordenes_trabajo')->countAllResults());
        self::assertSame(0, $this->database->table('orden_neumaticos')->countAllResults());
    }

    public function testTheLinkAdapterKeepsTheCompanyOfTheOrder(): void
    {
        $orderId = $this->insertOrder('2026-000999', 10);

        (new CodeIgniterWorkOrderNeumaticLinks($this->database))->record(7, $orderId, 44, '  Revisión  ', 12);

        $row = $this->database->table('orden_neumaticos')->where('orden_id', $orderId)->get()->getRowArray();
        self::assertNotNull($row);
        self::assertSame(7, (int) $row['empresa_id']);
        self::assertSame(44, (int) $row['neumatico_id']);
        self::assertSame('Revisión', $row['motivo']);
        self::assertSame(12, (int) $row['created_by']);
    }

    private function launcher(): CodeIgniterGomeriaOrderLauncher
    {
        $open = new OpenGomeriaWorkOrder(
            new CodeIgniterWorkOrderRepository($this->database),
            new FixedGomeriaNumberGenerator(),
            new CodeIgniterWorkOrderTransaction($this->database),
            new FixedGomeriaClock(),
            new CodeIgniterWorkOrderNeumaticLinks($this->database),
            $this->serviceTypes(),
            new CodeIgniterWorkOrderEquipmentDirectory($this->database),
        );

        return new CodeIgniterGomeriaOrderLauncher($open);
    }

    private function serviceTypes(): CodeIgniterWorkOrderServiceTypes
    {
        return new CodeIgniterWorkOrderServiceTypes($this->database);
    }

    private function command(): LaunchGomeriaOrderCommand
    {
        return new LaunchGomeriaOrderCommand(
            7,
            1,
            10,
            44,
            'Pinchadura en ruta',
            150_000,
            new DateTimeImmutable('2026-12-09 10:00:00'),
        );
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }

    private function insertOrder(string $number, int $equipmentId): int
    {
        $this->database->table('ordenes_trabajo')->insert([
            'numero' => $number,
            'empresa_id' => 7,
            'sucursal_id' => 1,
            'equipo_id' => $equipmentId,
            'origen' => 'GOMERIA',
            'prioridad' => 'MEDIA',
            'fecha_apertura' => '2026-12-09 09:00:00',
            'estado' => 'EMITIDA',
            'created_at' => '2026-12-09 09:00:00',
            'created_by' => 12,
        ]);

        return (int) $this->database->insertID();
    }

    /**
     * `ordenes_trabajo`, `orden_tareas` y `orden_estado_historial` recortadas a
     * las columnas que usa el launcher, con los tipos de las migraciones de
     * producción. La migración real de órdenes usa nombres de FK que SQLite no
     * acepta, por eso se replica el esquema en vez de ejecutarla.
     */
    private function buildWorkOrderTables(): void
    {
        $forge = Database::forge($this->database);

        $forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'numero' => ['type' => 'VARCHAR', 'constraint' => 20],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'sucursal_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'equipo_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'origen' => ['type' => 'VARCHAR', 'constraint' => 30],
            'plan_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'aviso_plan_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'tipo_servicio_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'prioridad' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'MEDIA'],
            'responsable_usuario_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'fecha_apertura' => ['type' => 'DATETIME'],
            'fecha_inicio' => ['type' => 'DATETIME', 'null' => true],
            'fecha_finalizacion' => ['type' => 'DATETIME', 'null' => true],
            'km_ingreso' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'horas_ingreso' => ['type' => 'DECIMAL', 'constraint' => '12,1', 'unsigned' => true, 'null' => true],
            'km_salida' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
            'horas_salida' => ['type' => 'DECIMAL', 'constraint' => '12,1', 'unsigned' => true, 'null' => true],
            'diagnostico' => ['type' => 'TEXT', 'null' => true],
            'estado' => ['type' => 'VARCHAR', 'constraint' => 30],
            'motivo_espera' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'motivo_cancelacion' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
            'created_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'updated_by' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->addUniqueKey(['empresa_id', 'numero'], 'uq_ot_empresa_numero');
        $forge->addUniqueKey(['empresa_id', 'id'], 'uq_ot_empresa_id');
        $forge->createTable('ordenes_trabajo', true);

        $forge->addField([
            'id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'orden_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'tarea_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'descripcion_solicitada' => ['type' => 'TEXT'],
            'obligatoria' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'orden' => ['type' => 'SMALLINT', 'constraint' => 5, 'unsigned' => true],
            'trabajo_realizado' => ['type' => 'TEXT', 'null' => true],
            'estado' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'PENDIENTE'],
            'responsable_usuario_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => true],
            'fecha_inicio' => ['type' => 'DATETIME', 'null' => true],
            'fecha_fin' => ['type' => 'DATETIME', 'null' => true],
            'observaciones' => ['type' => 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->addUniqueKey(['orden_id', 'orden'], 'uq_orden_tarea_posicion');
        $forge->createTable('orden_tareas', true);

        $forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'empresa_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'orden_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'estado_anterior' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'estado_nuevo' => ['type' => 'VARCHAR', 'constraint' => 30],
            'fecha' => ['type' => 'DATETIME'],
            'usuario_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'comentario' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('orden_estado_historial', true);
    }

    private function buildParents(): void
    {
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, estado VARCHAR(20) NOT NULL DEFAULT \'ACTIVO\', deleted_at DATETIME NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE planes_mantenimiento (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE avisos_plan (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE tareas_mantenimiento (id INTEGER PRIMARY KEY)');
        $this->database->query('CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NULL, codigo VARCHAR(50) NOT NULL UNIQUE, nombre VARCHAR(150) NOT NULL, descripcion TEXT NULL, activo TINYINT NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE neumaticos (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, numero VARCHAR(20) NOT NULL, UNIQUE (empresa_id, id))');

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'nombre' => 'TSA'],
            ['id' => 8, 'nombre' => 'Otra'],
        ]);
        $this->database->table('sucursales')->insert([
            'id' => 1, 'empresa_id' => 7, 'nombre' => 'Oberá', 'estado' => 1,
        ]);
        $this->database->table('usuarios')->insert(['id' => 12, 'nombre' => 'Carla Gómez']);
        $this->database->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 7, 'sucursal_id' => 1, 'codigo' => 'M40', 'patente' => 'AB123CD', 'estado' => 'ACTIVO',
        ]);
        $this->database->table('neumaticos')->insert([
            'id' => 44, 'empresa_id' => 7, 'numero' => 'TSA 181917',
        ]);
    }
}

final class FixedGomeriaNumberGenerator implements WorkOrderNumberGenerator
{
    public function next(int $companyId, int $year): WorkOrderNumber
    {
        return WorkOrderNumber::fromSequence($year, 1);
    }
}

final class FixedGomeriaClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-10 12:00:00');
    }
}
