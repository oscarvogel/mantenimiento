<?php

declare(strict_types=1);

use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Identity\ActorContext;
use App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate;
use App\Application\Measurement\Port\Clock as MeasurementClock;
use App\Application\Measurement\RegisterReadingCommand;
use App\Application\Measurement\RegisterReadingHandler;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\Port\Clock as PreventiveClock;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Database\Migrations\CreateChatbotConfirmations;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Infrastructure\Assets\CodeIgniterEquipmentRepository;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Chatbot\Confirmation\CodeIgniterConfirmationStore;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository;
use App\Infrastructure\MaintenanceCircuit\CodeIgniterReadingPreventiveUnitOfWork;
use App\Infrastructure\Measurement\CodeIgniterLaterReadingLookup;
use App\Infrastructure\Measurement\CodeIgniterReadingRepository;
use App\Infrastructure\Measurement\CodeIgniterUnitOfWork;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterMaintenanceNoticeRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPlanMantenimientoRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventiveAssetGateway;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\Services;
use PHPUnit\Framework\TestCase;

final class RegisterReadingConfirmationTest extends TestCase
{
    private const NOW_LOCAL = '2026-12-26 10:30:00';
    private const NOW_UTC = '2026-12-26 13:30:00';
    private const RECORDED_AT = '2026-12-26 10:00:00';

    /** @var list<BaseConnection> */
    private array $databases = [];

    protected function tearDown(): void
    {
        foreach ($this->databases as $database) {
            $database->close();
        }
        $this->databases = [];
        parent::tearDown();
    }

    public function testConfirmRegistersOnceReevaluatesAndReplayReturnsSameResult(): void
    {
        $db = $this->database();
        $service = $this->service($db);
        $proposal = $this->propose($service, ['kilometers' => 105_000, 'hours' => '121.5']);

        self::assertSame('PENDIENTE', $proposal['status']);
        self::assertStringContainsString('105.000 km', $proposal['preview']['summary']);
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame(99_999, (int) $db->table('equipos')->where('id', 10)->get()->getRow()->km_actual);

        $decision = $service->decide($this->actor(), $proposal['confirmation_id']);

        self::assertSame('EJECUTADA', $decision['status']);
        self::assertSame(
            'Lectura registrada: 105.000 km y 121,5 h. El odómetro del equipo quedó en 105.000 km. El horómetro del equipo quedó en 121,5 h. Quedó 1 plan vencido.',
            $decision['result']['summary'],
        );
        self::assertSame(105_000, $decision['result']['current_kilometers']);
        self::assertSame('121.5', $decision['result']['current_hours']);
        self::assertSame(1, $decision['result']['overdue_plans']);

        self::assertSame(2, $db->table('lecturas_equipo')->countAllResults());
        $reading = $db->table('lecturas_equipo')->where('id !=', 81)->get()->getRowArray();
        self::assertSame('2026-12-26 10:00:00', $reading['fecha_lectura']);
        self::assertSame(105_000, (int) $reading['kilometraje']);
        self::assertSame('121.5', $reading['horometro']);
        self::assertSame('MANUAL', $reading['origen']);
        self::assertStringStartsWith('AGENTE:', (string) $reading['referencia_origen']);
        self::assertLessThanOrEqual(100, strlen((string) $reading['referencia_origen']));
        self::assertSame(4, (int) $reading['usuario_id']);
        self::assertSame(0, (int) $reading['anulada']);

        $equipment = $db->table('equipos')->where('id', 10)->get()->getRowArray();
        self::assertSame(105_000, (int) $equipment['km_actual']);
        self::assertSame('121.5', $equipment['horas_actuales']);

        $notices = $db->table('avisos_plan')->get()->getResultArray();
        self::assertCount(1, $notices);
        self::assertSame('PENDIENTE', $notices[0]['estado_gestion']);
        self::assertSame('KILOMETRAJE', $notices[0]['criterios_disparadores']);
        self::assertSame(4, $db->table('auditoria')->countAllResults());
        $messagesAfterFirstConfirm = $db->table('mensajes')->countAllResults();

        $replay = $service->decide($this->actor(), $proposal['confirmation_id']);
        self::assertSame($decision, $replay);
        self::assertSame(2, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame(1, $db->table('avisos_plan')->countAllResults());
        self::assertSame(4, $db->table('auditoria')->countAllResults());
        self::assertSame($messagesAfterFirstConfirm, $db->table('mensajes')->countAllResults());
        self::assertSame(105_000, (int) $db->table('equipos')->where('id', 10)->get()->getRow()->km_actual);
    }

    public function testCancelCorrectAndExpiredProposalsDoNotPersistReadings(): void
    {
        $db = $this->database();
        $clock = new ConfirmationMutableClock(new DateTimeImmutable(self::NOW_UTC, new DateTimeZone('UTC')));
        $service = $this->service($db, $clock);

        foreach (['cancel', 'correct'] as $action) {
            $proposal = $this->propose($service, ['kilometers' => 105_000]);
            $decision = $service->decide($this->actor(), $proposal['confirmation_id'], $action);
            self::assertSame('CANCELADA', $decision['status']);
            self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
            self::assertSame(99_999, (int) $db->table('equipos')->where('id', 10)->get()->getRow()->km_actual);
            self::assertSame(0, $db->table('avisos_plan')->countAllResults());
        }

        $proposal = $this->propose($service, ['kilometers' => 105_000]);
        $clock->advance(601);
        $this->expectConfirmationError(
            fn () => $service->decide($this->actor(), $proposal['confirmation_id']),
            409,
        );
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame(99_999, (int) $db->table('equipos')->where('id', 10)->get()->getRow()->km_actual);
        self::assertSame(0, $db->table('avisos_plan')->countAllResults());
        $row = $db->table('chatbot_confirmaciones')
            ->where('confirmation_id', $proposal['confirmation_id'])
            ->get()->getRowArray();
        self::assertSame('VENCIDA', $row['estado']);
    }

    public function testChangedCurrentReadingBetweenPreviewAndConfirmationReturns409WithoutPersisting(): void
    {
        $db = $this->database();
        $service = $this->service($db);
        $proposal = $this->propose($service, ['kilometers' => 105_000]);

        // Otra lectura actualiza el equipo entre la vista previa y la confirmación.
        $db->table('equipos')->where('id', 10)->update(['km_actual' => 100_000]);

        $this->expectConfirmationError(
            fn () => $service->decide($this->actor(), $proposal['confirmation_id']),
            409,
        );
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame(100_000, (int) $db->table('equipos')->where('id', 10)->get()->getRow()->km_actual);
        self::assertSame(0, $db->table('avisos_plan')->countAllResults());
        self::assertSame(1, $db->table('auditoria')->countAllResults());
        self::assertSame('PENDIENTE', $db->table('chatbot_confirmaciones')
            ->where('confirmation_id', $proposal['confirmation_id'])
            ->get()->getRow()->estado);
    }

    public function testAuditFailureRollsBackReadingEquipmentNoticeAndConfirmation(): void
    {
        $db = $this->database();
        $service = $this->service($db);
        $proposal = $this->propose($service, ['kilometers' => 105_000]);

        $db->query("CREATE TRIGGER fail_agent_result BEFORE INSERT ON auditoria
            WHEN (SELECT COUNT(*) FROM lecturas_equipo) > 1
            BEGIN SELECT RAISE(ABORT, 'audit failure'); END");

        try {
            $service->decide($this->actor(), $proposal['confirmation_id']);
            self::fail('Se esperaba el fallo de auditoría.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('auditoría', $exception->getMessage());
        }

        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
        $equipment = $db->table('equipos')->where('id', 10)->get()->getRowArray();
        self::assertSame(99_999, (int) $equipment['km_actual']);
        self::assertSame('120.5', $equipment['horas_actuales']);
        self::assertSame(0, $db->table('avisos_plan')->countAllResults());
        self::assertSame(1, $db->table('auditoria')->countAllResults());
        $row = $db->table('chatbot_confirmaciones')
            ->where('confirmation_id', $proposal['confirmation_id'])
            ->get()->getRowArray();
        self::assertSame('PENDIENTE', $row['estado']);
        self::assertNull($row['resultado']);

        $db->resetTransStatus();
        $db->query('DROP TRIGGER fail_agent_result');
        $decision = $service->decide($this->actor(), $proposal['confirmation_id']);
        self::assertSame('EJECUTADA', $decision['status']);
        self::assertSame(2, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame(1, $db->table('avisos_plan')->countAllResults());
        self::assertSame(4, $db->table('auditoria')->countAllResults());
    }

    public function testDeniedPermissionForeignCompanyAndUnauthorizedBranchDoNotProposeOrReveal(): void
    {
        $db = $this->database();
        $service = $this->service($db);

        $this->expectConfirmationError(
            fn () => $service->propose(
                $this->actor(permissions: ['chatbot.usar']),
                3,
                9,
                RegisterReadingCapability::NAME,
                $this->arguments(),
            ),
            403,
        );

        $db->table('equipos')->insert([
            'id' => 11, 'empresa_id' => 6, 'sucursal_id' => 9, 'tipo_equipo_id' => 3,
            'codigo' => 'OTRO-01', 'patente' => 'ZZ999ZZ', 'estado' => 'ACTIVO',
            'fecha_alta' => '2026-01-01', 'km_actual' => 50_000, 'horas_actuales' => null,
            'deleted_at' => null,
        ]);
        try {
            $service->propose($this->actor(), 3, 9, RegisterReadingCapability::NAME, [
                'equipment_id' => 11,
                'recorded_at' => self::RECORDED_AT,
                'kilometers' => 60_000,
            ]);
            self::fail('No se puede proponer un equipo de otra empresa.');
        } catch (ConfirmationError $exception) {
            self::assertSame(404, $exception->getCode());
            self::assertStringNotContainsString('OTRO-01', $exception->getMessage());
        }

        $this->expectConfirmationError(
            fn () => $service->propose(
                $this->actor(branches: [8]),
                3,
                9,
                RegisterReadingCapability::NAME,
                $this->arguments(),
            ),
            403,
        );
        $this->expectConfirmationError(
            fn () => $service->propose(
                $this->actor(branches: [8]),
                3,
                8,
                RegisterReadingCapability::NAME,
                $this->arguments(['kilometers' => 105_000]),
            ),
            404,
        );

        self::assertSame(0, $db->table('chatbot_confirmaciones')->countAllResults());
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
    }

    public function testOffSwitchServiceHasNoCapabilitiesAndANewServiceCannotExecutePriorProposal(): void
    {
        $db = $this->database();
        $service = $this->service($db);
        $proposal = $this->propose($service, ['kilometers' => 105_000]);

        $offService = $this->service($db, capabilities: []);
        $this->expectConfirmationError(
            fn () => $offService->decide($this->actor(), $proposal['confirmation_id']),
            403,
        );
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
        self::assertSame('PENDIENTE', $db->table('chatbot_confirmaciones')
            ->where('confirmation_id', $proposal['confirmation_id'])
            ->get()->getRow()->estado);

        $previous = $_ENV['ai.agentWritesEnabled'] ?? null;
        try {
            $_ENV['ai.agentWritesEnabled'] = 'false';
            self::assertSame([], $this->capabilitiesOf(Services::chatConfirmation(false)));

            $_ENV['ai.agentWritesEnabled'] = 'true';
            $capabilities = $this->capabilitiesOf(Services::chatConfirmation(false));
            self::assertArrayHasKey(RegisterReadingCapability::NAME, $capabilities);
            self::assertInstanceOf(RegisterReadingCapability::class, $capabilities[RegisterReadingCapability::NAME]);
        } finally {
            if ($previous === null) {
                unset($_ENV['ai.agentWritesEnabled']);
            } else {
                $_ENV['ai.agentWritesEnabled'] = $previous;
            }
            Services::reset();
        }
    }

    public function testProcessMessageServiceOnlyGetsWritePortWhenSwitchIsOn(): void
    {
        $previous = $_ENV['ai.agentWritesEnabled'] ?? null;
        try {
            $_ENV['ai.agentWritesEnabled'] = 'false';
            $off = Services::processMessage(false);
            self::assertNull($this->privateProperty($off, 'writeProposer'));
            self::assertNull($this->privateProperty($off, 'registerReadingCapability'));

            $_ENV['ai.agentWritesEnabled'] = 'true';
            $on = Services::processMessage(false);
            self::assertInstanceOf(
                \App\Infrastructure\Chatbot\Confirmation\CodeIgniterAgentWriteProposer::class,
                $this->privateProperty($on, 'writeProposer'),
            );
            self::assertInstanceOf(
                RegisterReadingCapability::class,
                $this->privateProperty($on, 'registerReadingCapability'),
            );
        } finally {
            if ($previous === null) {
                unset($_ENV['ai.agentWritesEnabled']);
            } else {
                $_ENV['ai.agentWritesEnabled'] = $previous;
            }
            Services::reset();
        }
    }

    private function privateProperty(object $object, string $name): mixed
    {
        $property = new ReflectionProperty($object, $name);

        return $property->getValue($object);
    }

    public function testParityBetweenTraditionalUseCaseAndAgentReading(): void
    {
        $traditionalDb = $this->database();
        $agentDb = $this->database();

        $traditional = $this->coordinator($traditionalDb)->execute($this->actor(), new RegisterReadingCommand(
            equipmentId: 10,
            recordedAt: new DateTimeImmutable(
                self::RECORDED_AT,
                new DateTimeZone('America/Argentina/Buenos_Aires'),
            ),
            kilometers: 105_000,
            hours: '121.5',
            origin: 'MANUAL',
        ));

        $service = $this->service($agentDb);
        $proposal = $this->propose($service, ['kilometers' => 105_000, 'hours' => '121.5']);
        $decision = $service->decide($this->actor(), $proposal['confirmation_id']);

        self::assertSame($traditional['preventive']['overdue'], $decision['result']['overdue_plans']);
        $this->assertSameRows(
            ['km_actual', 'horas_actuales', 'estado', 'sucursal_id', 'tipo_equipo_id'],
            $traditionalDb->table('equipos')->where('id', 10)->get()->getRowArray(),
            $agentDb->table('equipos')->where('id', 10)->get()->getRowArray(),
        );
        $this->assertSameRows(
            ['fecha_lectura', 'kilometraje', 'horometro', 'origen', 'usuario_id', 'anulada', 'observaciones'],
            $traditionalDb->table('lecturas_equipo')->orderBy('id', 'DESC')->get()->getRowArray(),
            $agentDb->table('lecturas_equipo')->orderBy('id', 'DESC')->get()->getRowArray(),
        );
        self::assertSame(1, $traditionalDb->table('avisos_plan')->countAllResults());
        self::assertSame(1, $agentDb->table('avisos_plan')->countAllResults());
        $this->assertSameRows(
            ['plan_id', 'equipo_id', 'estado_calculado', 'criterios_disparadores', 'estado_gestion', 'fecha_deteccion'],
            $traditionalDb->table('avisos_plan')->get()->getRowArray(),
            $agentDb->table('avisos_plan')->get()->getRowArray(),
        );
    }

    public function testConfirmedReadingAddsAssistantMessageOnceAcrossReplay(): void
    {
        $db = $this->database();
        $service = $this->service($db, withMessages: true);
        $messagesBefore = $db->table('mensajes')->countAllResults();
        $proposal = $this->propose($service, ['kilometers' => 105_000]);

        $decision = $service->decide($this->actor(), $proposal['confirmation_id']);
        self::assertSame('EJECUTADA', $decision['status']);
        $summary = 'Lectura registrada: 105.000 km. El odómetro del equipo quedó en 105.000 km. Quedó 1 plan vencido.';
        self::assertSame($summary, $decision['result']['summary']);
        self::assertSame($messagesBefore + 1, $db->table('mensajes')->countAllResults());
        $message = $db->table('mensajes')->orderBy('id', 'DESC')->get()->getRowArray();
        self::assertSame('assistant', $message['role']);
        self::assertSame($summary, $message['content']);
        self::assertSame(3, (int) $message['conversacion_id']);

        $replay = $service->decide($this->actor(), $proposal['confirmation_id']);
        self::assertSame($decision, $replay);
        self::assertSame($messagesBefore + 1, $db->table('mensajes')->countAllResults());
        self::assertSame(2, $db->table('lecturas_equipo')->countAllResults());
    }

    public function testAuditFailureRollsBackConfirmedReadingConversationMessage(): void
    {
        $db = $this->database();
        $service = $this->service($db, withMessages: true);
        $messagesBefore = $db->table('mensajes')->countAllResults();
        $proposal = $this->propose($service, ['kilometers' => 105_000]);

        $db->query("CREATE TRIGGER fail_agent_message_result BEFORE INSERT ON auditoria
            WHEN (SELECT COUNT(*) FROM lecturas_equipo) > 1
            BEGIN SELECT RAISE(ABORT, 'audit failure'); END");

        try {
            $service->decide($this->actor(), $proposal['confirmation_id']);
            self::fail('Se esperaba el fallo de auditoría.');
        } catch (RuntimeException) {
        }

        self::assertSame($messagesBefore, $db->table('mensajes')->countAllResults());
        self::assertSame(1, $db->table('lecturas_equipo')->countAllResults());
    }

    /** @param array<string, mixed> $values */
    private function propose(ConfirmationService $service, array $values): array
    {
        return $service->propose(
            $this->actor(),
            3,
            9,
            RegisterReadingCapability::NAME,
            $this->arguments($values),
        );
    }

    /** @param array<string, mixed> $values @return array<string, mixed> */
    private function arguments(array $values = []): array
    {
        return $values + [
            'equipment_id' => 10,
            'recorded_at' => self::RECORDED_AT,
        ];
    }

    private function actor(
        array $permissions = ['chatbot.usar', 'lecturas.cargar'],
        array $branches = [9],
    ): ActorContext {
        return new ActorContext(4, 5, false, false, ['Operador'], $permissions, $branches);
    }

    private function service(
        BaseConnection $db,
        ?ChatClock $clock = null,
        ?array $capabilities = null,
        bool $withMessages = false,
    ): ConfirmationService {
        $clock ??= new ConfirmationMutableClock(new DateTimeImmutable(self::NOW_UTC, new DateTimeZone('UTC')));

        return new ConfirmationService(
            new CodeIgniterConfirmationStore($db),
            new CodeIgniterConversationRepository($db),
            new CodeIgniterAuditTrail($db),
            $capabilities ?? [RegisterReadingCapability::NAME => $this->capability($db)],
            600,
            $clock,
            $withMessages ? new CodeIgniterMessageRepository($db) : null,
        );
    }

    private function capability(BaseConnection $db): RegisterReadingCapability
    {
        return new RegisterReadingCapability(
            new CodeIgniterEquipmentRepository($db),
            $this->coordinator($db),
            $this->measurementClock(),
        );
    }

    private function coordinator(BaseConnection $db): RegisterReadingAndReevaluate
    {
        $equipment = new CodeIgniterEquipmentRepository($db);
        $notices = new CodeIgniterMaintenanceNoticeRepository($db);
        $clock = new ConfirmationFixedClock(new DateTimeImmutable(
            self::NOW_LOCAL,
            new DateTimeZone('America/Argentina/Buenos_Aires'),
        ));

        return new RegisterReadingAndReevaluate(
            new RegisterReadingHandler(
                $equipment,
                new CodeIgniterReadingRepository($db),
                new CodeIgniterUnitOfWork($db),
                new CodeIgniterLaterReadingLookup($db),
            ),
            new ReevaluateEquipmentAfterReading(
                new CodeIgniterPlanMantenimientoRepository($db),
                new CodeIgniterPreventiveAssetGateway($db),
                $clock,
                new EvaluadorVencimiento(),
                new MaterializarAvisoVencido($notices),
                $notices,
            ),
            new CodeIgniterReadingPreventiveUnitOfWork($db),
            $clock,
        );
    }

    private function measurementClock(): MeasurementClock
    {
        return new ConfirmationFixedClock(new DateTimeImmutable(
            self::NOW_LOCAL,
            new DateTimeZone('America/Argentina/Buenos_Aires'),
        ));
    }

    /** @return array<string, mixed> */
    private function capabilitiesOf(ConfirmationService $service): array
    {
        $property = new ReflectionProperty(ConfirmationService::class, 'capabilities');
        $value = $property->getValue($service);
        self::assertIsArray($value);

        return $value;
    }

    private function expectConfirmationError(callable $operation, int $code): void
    {
        try {
            $operation();
            self::fail('Se esperaba un error de confirmación.');
        } catch (ConfirmationError $exception) {
            self::assertSame($code, $exception->getCode());
        }
    }

    private function database(): BaseConnection
    {
        if (! extension_loaded('sqlite3')) {
            self::markTestSkipped('Se requiere sqlite3.');
        }

        $db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => false,
            'foreignKeys' => true,
        ], false);
        $this->databases[] = $db;
        $this->fixture($db);

        return $db;
    }

    private function fixture(BaseConnection $db): void
    {
        $tables = [
            'empresas' => 'id INTEGER PRIMARY KEY, estado INTEGER, ia_habilitada INTEGER DEFAULT 1, deleted_at DATETIME NULL',
            'usuarios' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, activo INTEGER, es_superadmin INTEGER DEFAULT 0, deleted_at DATETIME NULL',
            'sucursales' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, codigo TEXT, estado INTEGER, deleted_at DATETIME NULL, UNIQUE (empresa_id, id)',
            'conversaciones' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, usuario_id INTEGER, titulo TEXT, created_at DATETIME, updated_at DATETIME',
            'mensajes' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, conversacion_id INTEGER, role TEXT, content TEXT, tool_calls TEXT, tool_call_id TEXT, tokens_used INTEGER, created_at DATETIME',
            'tipos_equipo' => 'id INTEGER PRIMARY KEY, nombre TEXT, controla_km INTEGER, controla_horas INTEGER, activo INTEGER DEFAULT 1',
            'marcas' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT',
            'modelos' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT',
            'equipos' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER, '
                . 'codigo TEXT, patente TEXT NULL, marca_id INTEGER NULL, modelo_id INTEGER NULL, anio INTEGER NULL, '
                . 'chasis TEXT NULL, motor TEXT NULL, capacidad_tanque_litros INTEGER NULL, km_actual BIGINT NULL, '
                . 'horas_actuales TEXT NULL, estado VARCHAR(20), fecha_alta TEXT NULL, fecha_baja TEXT NULL, '
                . 'observaciones TEXT NULL, deleted_at TEXT NULL, updated_at TEXT NULL, updated_by INTEGER NULL',
            'lecturas_equipo' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER, '
                . 'fecha_lectura TEXT, kilometraje BIGINT NULL, horometro TEXT NULL, origen TEXT, referencia_origen TEXT NULL, '
                . 'usuario_id INTEGER NULL, motivo_correccion TEXT NULL, lectura_corregida_id INTEGER NULL, '
                . 'observaciones TEXT NULL, anulada INTEGER DEFAULT 0, anulada_at TEXT NULL, anulada_por INTEGER NULL, '
                . 'motivo_anulacion TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL',
            'tipos_servicio' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, activo INTEGER DEFAULT 1, '
                . 'intervalo_km BIGINT NULL, intervalo_horas TEXT NULL, intervalo_dias INTEGER NULL, '
                . 'anticipacion_km BIGINT NULL, anticipacion_horas TEXT NULL, anticipacion_dias INTEGER NULL, prioridad TEXT NULL',
            'planes_mantenimiento' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER, tipo_servicio_id INTEGER, '
                . 'origen_plantilla_id INTEGER NULL, origen_plantilla_item_id INTEGER NULL, '
                . 'intervalo_km BIGINT NULL, intervalo_horas TEXT NULL, intervalo_dias INTEGER NULL, '
                . 'anticipacion_km BIGINT NULL, anticipacion_horas TEXT NULL, anticipacion_dias INTEGER NULL, '
                . 'base_km BIGINT NULL, base_horas TEXT NULL, base_fecha TEXT NULL, '
                . 'proximo_km BIGINT NULL, proximas_horas TEXT NULL, proxima_fecha TEXT NULL, '
                . 'prioridad TEXT, activo INTEGER DEFAULT 1, clave_activa INTEGER NULL, observaciones TEXT NULL, '
                . 'created_by INTEGER NULL, updated_by INTEGER NULL, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL',
            'avisos_plan' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, plan_id INTEGER, equipo_id INTEGER, '
                . 'clave_ciclo TEXT, estado_calculado TEXT, criterios_disparadores TEXT, detalle_evaluacion TEXT NULL, '
                . 'fecha_deteccion TEXT, estado_gestion TEXT, fecha_resolucion TEXT NULL, motivo_resolucion TEXT NULL, '
                . 'created_by INTEGER NULL, created_at TEXT NULL, updated_at TEXT NULL',
            'ordenes_trabajo' => 'id INTEGER PRIMARY KEY, numero TEXT, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER, '
                . 'plan_id INTEGER NULL, estado TEXT, fecha_finalizacion TEXT NULL, km_salida BIGINT NULL, '
                . 'horas_salida TEXT NULL, trabajo_realizado TEXT NULL, updated_at TEXT NULL, updated_by INTEGER NULL',
            'orden_estado_historial' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, orden_id INTEGER, estado_anterior TEXT, '
                . 'estado_nuevo TEXT, fecha TEXT, usuario_id INTEGER, comentario TEXT, created_at TEXT NULL',
        ];
        foreach ($tables as $table => $columns) {
            $db->query("CREATE TABLE {$table} ({$columns})");
        }

        require_once APPPATH . 'Database/Migrations/2026-12-17-120000_CreateChatbotConfirmations.php';
        (new CreateChatbotConfirmations(Database::forge($db)))->up();
        $db->query('CREATE TABLE auditoria (
            id INTEGER PRIMARY KEY, empresa_id INT, sucursal_id INT, actor_usuario_id INT,
            actor_empresa_id INT, alcance VARCHAR(20), accion VARCHAR(100), entidad VARCHAR(100),
            entidad_id VARCHAR(64), valores_anteriores LONGTEXT, valores_nuevos LONGTEXT,
            motivo VARCHAR(255), ip VARCHAR(45), user_agent VARCHAR(255), request_id CHAR(36),
            fecha DATETIME, created_at DATETIME
        )');

        $db->table('empresas')->insert(['id' => 5, 'estado' => 1, 'ia_habilitada' => 1]);
        $db->table('sucursales')->insertBatch([
            ['id' => 9, 'empresa_id' => 5, 'nombre' => 'Base', 'codigo' => 'A', 'estado' => 1],
            ['id' => 8, 'empresa_id' => 5, 'nombre' => 'Norte', 'codigo' => 'B', 'estado' => 1],
        ]);
        $db->table('usuarios')->insert([
            'id' => 4, 'empresa_id' => 5, 'nombre' => 'Operador', 'activo' => 1, 'es_superadmin' => 0,
        ]);
        $db->table('conversaciones')->insert([
            'id' => 3, 'empresa_id' => 5, 'usuario_id' => 4, 'titulo' => 'Prueba',
            'created_at' => '2026-12-26 08:00:00', 'updated_at' => '2026-12-26 08:00:00',
        ]);
        $db->table('tipos_equipo')->insert([
            'id' => 3, 'nombre' => 'Camión', 'controla_km' => 1, 'controla_horas' => 1, 'activo' => 1,
        ]);
        $db->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 3,
            'codigo' => 'CAM-01', 'patente' => 'AB589ZB', 'estado' => 'ACTIVO',
            'fecha_alta' => '2026-01-01', 'km_actual' => 99_999, 'horas_actuales' => '120.5',
            'deleted_at' => null,
        ]);
        $db->table('tipos_servicio')->insert([
            'id' => 3, 'empresa_id' => 5, 'activo' => 1,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'prioridad' => 'MEDIA',
        ]);
        $db->table('planes_mantenimiento')->insert([
            'id' => 12, 'empresa_id' => 5, 'equipo_id' => 10, 'tipo_servicio_id' => 3,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'base_km' => 90_000, 'base_horas' => null, 'base_fecha' => null,
            'proximo_km' => 100_000, 'proximas_horas' => null, 'proxima_fecha' => null,
            'prioridad' => 'MEDIA', 'activo' => 1, 'clave_activa' => 1, 'created_by' => 4, 'deleted_at' => null,
        ]);
        $db->table('lecturas_equipo')->insert([
            'id' => 81, 'empresa_id' => 5, 'sucursal_id' => 9, 'equipo_id' => 10,
            'fecha_lectura' => '2026-12-01 08:00:00', 'kilometraje' => 99_999, 'horometro' => '120.5',
            'origen' => 'MANUAL', 'referencia_origen' => null, 'usuario_id' => 4,
            'observaciones' => null, 'motivo_correccion' => null, 'lectura_corregida_id' => null,
            'anulada' => 0, 'anulada_at' => null, 'anulada_por' => null, 'motivo_anulacion' => null,
        ]);
    }

    /**
     * @param list<string> $fields
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertSameRows(array $fields, array $expected, array $actual): void
    {
        foreach ($fields as $field) {
            self::assertSame($expected[$field] ?? null, $actual[$field] ?? null, $field);
        }
    }
}

final class ConfirmationMutableClock implements ChatClock
{
    public function __construct(private DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify('+' . $seconds . ' seconds');
    }
}

final class ConfirmationFixedClock implements MeasurementClock, PreventiveClock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
