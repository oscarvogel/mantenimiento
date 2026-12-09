<?php

declare(strict_types=1);

namespace Tests\Database\Neumaticos;

use App\Application\Assets\Port\EquipmentRepository;
use App\Application\Identity\ActorContext;
use App\Application\Measurement\RegisterReadingHandler;
use App\Application\Neumaticos\NeumaticDetachment;
use App\Application\Neumaticos\Port\NeumaticClock;
use App\Application\Neumaticos\SendNeumaticToGomeria;
use App\Application\WorkOrders\OpenGomeriaWorkOrder;
use App\Application\WorkOrders\Port\Clock as WorkOrderClock;
use App\Application\WorkOrders\Port\WorkOrderNeumaticLinks;
use App\Application\WorkOrders\Port\WorkOrderNumberGenerator;
use App\Database\Migrations\CreateNeumaticoColocaciones;
use App\Database\Migrations\CreateNeumaticosTables;
use App\Database\Migrations\CreateOrdenNeumaticos;
use App\Database\Migrations\SeedTipoServicioGomeria;
use App\Domain\Assets\Equipment;
use App\Domain\Assets\EquipmentType;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Domain\WorkOrders\WorkOrderNumber;
use App\Infrastructure\Measurement\CodeIgniterReadingRepository;
use App\Infrastructure\Measurement\CodeIgniterUnitOfWork;
use App\Infrastructure\Neumaticos\CodeIgniterGomeriaOrderLauncher;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork;
use App\Infrastructure\Neumaticos\MeasurementNeumaticReadingRecorder;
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
use RuntimeException;

/**
 * Rollback real entre Neumáticos y WorkOrders sobre una sola conexión.
 *
 * `CodeIgniterNeumaticsUnitOfWork` abre la transacción externa y
 * `CodeIgniterWorkOrderTransaction` anida otra sobre la misma conexión. Este
 * test usa los adaptadores reales de persistencia, lectura y OT: si la orden
 * no se puede abrir, la base no conserva la extracción, la lectura, el cambio
 * de estado ni el vínculo.
 */
final class GomeriaWorkOrderRollbackTest extends TestCase
{
    private BaseConnection $database;
    private int $equipmentId = 20;
    private int $tireId;
    private bool $failLink = false;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El rollback de gomería requiere sqlite3.');
        }

        foreach ([
            '2026-11-25-100000_CreateNeumaticosTables',
            '2026-11-25-150000_CreateNeumaticoColocaciones',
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

        (new CreateNeumaticosTables(Database::forge($this->database)))->up();
        (new CreateNeumaticoColocaciones(Database::forge($this->database)))->up();
        (new CreateOrdenNeumaticos(Database::forge($this->database)))->up();
        (new SeedTipoServicioGomeria(Database::forge($this->database)))->up();

        $this->buildReadingTable();
        $this->tireId = $this->registerMountedTire();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testAMountedTireIsExtractedRecordedAndSentToGomeria(): void
    {
        $result = $this->send()->execute(
            $this->operator(),
            $this->tireId,
            'Pinchadura en ruta',
            112_500,
            new DateTimeImmutable('2026-12-10 12:00:00'),
        );

        self::assertSame('OT-2026-000001', $result['workOrderNumber']);

        // El neumático quedó extraído y en reparación.
        $tire = $this->database->table('neumaticos')->where('id', $this->tireId)->get()->getRowArray();
        self::assertSame('EN_REPARACION', $tire['estado']);

        $mounting = $this->database->table('neumatico_colocaciones')
            ->where('neumatico_id', $this->tireId)->get()->getRowArray();
        self::assertNull($mounting['activa']);
        self::assertSame('2026-12-10 12:00:00', $mounting['fecha_extraccion']);
        self::assertSame(112_500, (int) $mounting['km_extraccion']);

        $log = $this->database->table('neumatico_estado_historial')
            ->where('neumatico_id', $this->tireId)->orderBy('id', 'ASC')->get()->getResultArray();
        self::assertSame(['NUEVA', 'EN_REPARACION'], array_column($log, 'estado'));
        self::assertSame('Pinchadura en ruta', $log[1]['motivo']);

        // La lectura del equipo se registró con origen NEUMATICO.
        $reading = $this->database->table('lecturas_equipo')->get()->getRowArray();
        self::assertNotNull($reading);
        self::assertSame('NEUMATICO', $reading['origen']);
        self::assertSame($this->equipmentId, (int) $reading['equipo_id']);
        self::assertSame(112_500, (int) $reading['kilometraje']);

        // La OT quedó en el historial del equipo, no en la sucursal del neumático.
        $order = $this->database->table('ordenes_trabajo')->get()->getRowArray();
        self::assertNotNull($order);
        self::assertSame('GOMERIA', $order['origen']);
        self::assertSame(2, (int) $order['sucursal_id']);
        self::assertSame($this->equipmentId, (int) $order['equipo_id']);
        self::assertSame(112_500, (int) $order['km_ingreso']);
        self::assertSame((int) $this->database->table('tipos_servicio')->where('codigo', 'GOMERIA')->get()->getRowArray()['id'], (int) $order['tipo_servicio_id']);

        $links = $this->database->table('orden_neumaticos')->get()->getResultArray();
        self::assertCount(1, $links);
        self::assertSame((int) $order['id'], (int) $links[0]['orden_id']);
        self::assertSame($this->tireId, (int) $links[0]['neumatico_id']);
    }

    public function testAFailureInsideTheWorkOrderTransactionRollsBackTheWholeSend(): void
    {
        $this->failLink = true;

        try {
            $this->send()->execute(
                $this->operator(),
                $this->tireId,
                'Pinchadura en ruta',
                112_500,
                new DateTimeImmutable('2026-12-10 12:00:00'),
            );
            self::fail('El envío siguió aunque el vínculo de la OT no se pudo escribir.');
        } catch (RuntimeException $exception) {
            self::assertSame('Fallo simulado al vincular la OT.', $exception->getMessage());
        }

        // La OT ya se había insertado dentro de la transacción anidada; el
        // rollback externo deshace también esa escritura.
        self::assertSame(0, $this->database->table('ordenes_trabajo')->countAllResults(), 'No quedó la OT a medias.');
        self::assertSame(0, $this->database->table('orden_neumaticos')->countAllResults(), 'No quedó el vínculo.');
        self::assertSame(0, $this->database->table('lecturas_equipo')->countAllResults(), 'No hay lectura nueva.');
        self::assertSame('NUEVA', $this->database->table('neumaticos')->where('id', $this->tireId)->get()->getRowArray()['estado']);
        self::assertSame(1, (int) $this->database->table('neumatico_colocaciones')->where('neumatico_id', $this->tireId)->get()->getRowArray()['activa']);
    }

    public function testWithoutTheActiveServiceTypeNothingStaysHalfDone(): void
    {
        $this->database->table('tipos_servicio')->where('codigo', 'GOMERIA')->update(['activo' => 0]);

        try {
            $this->send()->execute(
                $this->operator(),
                $this->tireId,
                'Pinchadura en ruta',
                112_500,
                new DateTimeImmutable('2026-12-10 12:00:00'),
            );
            self::fail('La gomería se abrió sin el tipo de servicio activo.');
        } catch (DomainException $exception) {
            self::assertSame('Falta el tipo de servicio Gomería en el catálogo.', $exception->getMessage());
        }

        $tire = $this->database->table('neumaticos')->where('id', $this->tireId)->get()->getRowArray();
        self::assertSame('NUEVA', $tire['estado'], 'El estado no cambió.');

        $mounting = $this->database->table('neumatico_colocaciones')
            ->where('neumatico_id', $this->tireId)->get()->getRowArray();
        self::assertSame(1, (int) $mounting['activa'], 'La colocación sigue abierta.');
        self::assertNull($mounting['fecha_extraccion']);

        self::assertSame(0, $this->database->table('lecturas_equipo')->countAllResults(), 'No hay lectura nueva.');
        self::assertSame(0, $this->database->table('ordenes_trabajo')->countAllResults(), 'No hay OT.');
        self::assertSame(0, $this->database->table('orden_neumaticos')->countAllResults(), 'No hay vínculo.');
        self::assertSame(1, $this->database->table('neumatico_estado_historial')
            ->where('neumatico_id', $this->tireId)->countAllResults(), 'No hay cambio de estado nuevo.');
    }

    private function send(): SendNeumaticToGomeria
    {
        $repository = new CodeIgniterNeumaticRepository($this->database);
        $fixedNow = new RollbackGomeriaNow('2026-12-10 12:00:00');

        $readings = new MeasurementNeumaticReadingRecorder(new RegisterReadingHandler(
            new FixtureEquipmentRepository($this->equipment()),
            new CodeIgniterReadingRepository($this->database),
            new CodeIgniterUnitOfWork($this->database),
        ));

        $open = new OpenGomeriaWorkOrder(
            new CodeIgniterWorkOrderRepository($this->database),
            new RollbackGomeriaNumberGenerator(),
            new CodeIgniterWorkOrderTransaction($this->database),
            new RollbackWorkOrderNow('2026-12-10 12:00:00'),
            $this->failLink ? new ThrowingWorkOrderNeumaticLinks() : new CodeIgniterWorkOrderNeumaticLinks($this->database),
            new CodeIgniterWorkOrderServiceTypes($this->database),
            new CodeIgniterWorkOrderEquipmentDirectory($this->database),
        );

        return new SendNeumaticToGomeria(
            $repository,
            new NeumaticDetachment($readings),
            new CodeIgniterNeumaticsUnitOfWork($this->database),
            $fixedNow,
            new CodeIgniterGomeriaOrderLauncher($open),
        );
    }

    private function equipment(): Equipment
    {
        return Equipment::reconstitute(
            $this->equipmentId,
            7,
            2,
            new EquipmentType(1, 'Tractor', true, false),
            'M20',
            'AB123CD',
            'ACTIVO',
            new DateTimeImmutable('2026-01-01'),
            null,
            null,
            100_000,
            null,
        );
    }

    private function registerMountedTire(): int
    {
        $tire = Neumatic::register(7, 1, new NeumaticNumber('TSA 181917'), new DateTimeImmutable('2026-11-01'));
        $tire->mount($this->equipmentId, new NeumaticPosition(2, 'D', 'I'), new DateTimeImmutable('2026-11-02 08:00:00'), 100_000);

        return (new CodeIgniterNeumaticRepository($this->database))->add($tire, 12);
    }

    private function operator(): ActorContext
    {
        return new ActorContext(12, 7, false, true, [], ['neumaticos.operar'], []);
    }

    private function buildParents(): void
    {
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)');
        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL, controla_km TINYINT NOT NULL DEFAULT 1, controla_horas TINYINT NOT NULL DEFAULT 0)');
        $this->database->query(
            'CREATE TABLE equipos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'tipo_equipo_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, '
            . 'marca_id INTEGER NULL, modelo_id INTEGER NULL, anio SMALLINT NULL, chasis VARCHAR(50) NULL, '
            . 'motor VARCHAR(50) NULL, capacidad_tanque_litros INTEGER NULL, km_actual INTEGER NULL, '
            . 'horas_actuales DECIMAL(12,1) NULL, estado VARCHAR(20) NOT NULL DEFAULT \'ACTIVO\', '
            . 'fecha_alta DATE NOT NULL, fecha_baja DATE NULL, observaciones TEXT NULL, '
            . 'deleted_at DATETIME NULL, updated_at DATETIME NULL, updated_by INTEGER NULL, '
            . 'UNIQUE (empresa_id, id))'
        );
        $this->database->query('CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NULL, codigo VARCHAR(50) NOT NULL UNIQUE, nombre VARCHAR(150) NOT NULL, descripcion TEXT NULL, activo TINYINT NOT NULL DEFAULT 1, created_at DATETIME NULL, updated_at DATETIME NULL)');

        $this->database->table('empresas')->insertBatch([['id' => 7, 'nombre' => 'TSA'], ['id' => 8, 'nombre' => 'Otra']]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'nombre' => 'Oberá', 'estado' => 1],
            ['id' => 2, 'empresa_id' => 7, 'nombre' => 'Posadas', 'estado' => 1],
        ]);
        $this->database->table('usuarios')->insert(['id' => 12, 'nombre' => 'Carla Gómez']);
        $this->database->table('tipos_equipo')->insert(['id' => 1, 'nombre' => 'Tractor', 'controla_km' => 1, 'controla_horas' => 0]);
        $this->database->table('equipos')->insert([
            'id' => 20, 'empresa_id' => 7, 'sucursal_id' => 2, 'tipo_equipo_id' => 1,
            'codigo' => 'M20', 'patente' => 'AB123CD', 'km_actual' => 100_000,
            'estado' => 'ACTIVO', 'fecha_alta' => '2026-01-01',
        ]);
    }

    private function buildReadingTable(): void
    {
        $this->database->query(
            'CREATE TABLE lecturas_equipo ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'equipo_id INTEGER NOT NULL, fecha_lectura DATETIME NOT NULL, kilometraje INTEGER NULL, '
            . 'horometro DECIMAL(12,1) NULL, origen VARCHAR(20) NOT NULL, referencia_origen VARCHAR(100) NULL, '
            . 'usuario_id INTEGER NULL, motivo_correccion VARCHAR(255) NULL, lectura_corregida_id INTEGER NULL, '
            . 'observaciones TEXT NULL, anulada TINYINT NOT NULL DEFAULT 0, created_at DATETIME NULL, updated_at DATETIME NULL)'
        );
    }

    /**
     * `ordenes_trabajo`, `orden_tareas` y `orden_estado_historial` recortadas a
     * las columnas que usa WorkOrders, con los tipos de las migraciones reales.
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
}

/**
 * Equipo de prueba para Medición.
 *
 * Solo reemplaza el acceso al equipo: el registro de la lectura lo hace el
 * adaptador real `CodeIgniterReadingRepository`. `CodeIgniterEquipmentRepository`
 * agrega `FOR UPDATE`, que SQLite no admite, por eso este doble conserva el
 * agregado en memoria; la transacción y el destino de la lectura siguen siendo
 * los reales.
 */
final class FixtureEquipmentRepository implements EquipmentRepository
{
    public function __construct(private readonly Equipment $equipment)
    {
    }

    public function codeExists(int $companyId, string $code): bool
    {
        return false;
    }

    public function add(Equipment $equipment, int $actorUserId): int
    {
        throw new DomainException('El test no da de alta equipos.');
    }

    public function findForUpdate(int $equipmentId, int $companyId): ?Equipment
    {
        return $equipmentId === $this->equipment->id() && $companyId === $this->equipment->companyId()
            ? $this->equipment
            : null;
    }

    public function updateCurrentUsage(Equipment $equipment, int $actorUserId): void
    {
    }
}

final class RollbackGomeriaNow implements NeumaticClock
{
    public function __construct(private readonly string $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->now);
    }
}

final class RollbackWorkOrderNow implements WorkOrderClock
{
    public function __construct(private readonly string $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->now);
    }
}

final class ThrowingWorkOrderNeumaticLinks implements WorkOrderNeumaticLinks
{
    public function record(int $companyId, int $workOrderId, int $neumaticId, string $reason, int $actorUserId): void
    {
        throw new RuntimeException('Fallo simulado al vincular la OT.');
    }
}

final class RollbackGomeriaNumberGenerator implements WorkOrderNumberGenerator
{
    public function next(int $companyId, int $year): WorkOrderNumber
    {
        return WorkOrderNumber::fromSequence($year, 1);
    }
}
