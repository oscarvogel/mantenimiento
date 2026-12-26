<?php

declare(strict_types=1);

use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmableCapability;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Chatbot\Confirmation\RegisterReadingCapability;
use App\Application\Chatbot\Handler\ProcessMessageHandler;
use App\Application\Chatbot\Port\AIProvider;
use App\Application\Chatbot\Port\AIResponse;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Chatbot\Port\ToolExecutor;
use App\Application\Identity\ActorContext;
use App\Database\Migrations\CreateChatbotConfirmations;
use App\Database\Migrations\CreateChatbotRequestLimits;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Chatbot\Confirmation\CodeIgniterAgentWriteProposer;
use App\Infrastructure\Chatbot\Confirmation\CodeIgniterConfirmationStore;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;

final class ChatbotRegisterReadingHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private BaseConnection $database;
    private string $originalPrefix;
    private const BASE = 'mantenimiento/chatbot/';

    /** @var \stdClass */
    private $capabilityState;

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();
        $db = db_connect();
        if ($db->DBDriver !== 'SQLite3' || $db->getDatabase() !== ':memory:') {
            self::markTestSkipped('Este escenario usa solo SQLite en memoria.');
        }
        $this->database = $db;
        $this->originalPrefix = $db->getPrefix();
        $db->setPrefix('cr_');

        $schema = [
            'empresas' => 'id INTEGER PRIMARY KEY, estado INTEGER, ia_habilitada INTEGER, deleted_at DATETIME',
            'sucursales' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, codigo TEXT, estado INTEGER, deleted_at DATETIME, UNIQUE(empresa_id,id)',
            'usuarios' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, es_superadmin INTEGER, activo INTEGER, deleted_at DATETIME',
            'roles' => 'id INTEGER PRIMARY KEY, nombre TEXT, descripcion TEXT',
            'permisos' => 'id INTEGER PRIMARY KEY, clave TEXT',
            'usuario_roles' => 'usuario_id INTEGER, rol_id INTEGER',
            'rol_permisos' => 'rol_id INTEGER, permiso_id INTEGER',
            'usuario_sucursales' => 'usuario_id INTEGER, sucursal_id INTEGER',
            'mensajes' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, conversacion_id INTEGER, role TEXT, content TEXT, tool_calls TEXT, tool_call_id TEXT, tokens_used INTEGER, created_at DATETIME',
            'conversaciones' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, usuario_id INTEGER, titulo TEXT, created_at DATETIME, updated_at DATETIME',
            'equipos' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, codigo TEXT, patente TEXT NULL, km_actual BIGINT NULL, horas_actuales TEXT NULL, estado VARCHAR(20), deleted_at TEXT NULL',
            'lecturas_equipo' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, equipo_id INTEGER, idempotency_key TEXT, created_at DATETIME NULL',
            'auditoria' => 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INT, sucursal_id INT, actor_usuario_id INT, actor_empresa_id INT, alcance VARCHAR(20), accion VARCHAR(100), entidad VARCHAR(100), entidad_id VARCHAR(64), valores_anteriores LONGTEXT, valores_nuevos LONGTEXT, motivo VARCHAR(255), ip VARCHAR(45), user_agent VARCHAR(255), request_id CHAR(36), fecha DATETIME, created_at DATETIME',
        ];
        foreach ($schema as $name => $fields) {
            $db->query("CREATE TABLE cr_{$name} ({$fields})");
        }
        $db->query('INSERT INTO cr_empresas VALUES (7, 1, 1, NULL)');
        $db->query("INSERT INTO cr_sucursales VALUES (1, 7, 'Base', 'A', 1, NULL)");
        $db->query("INSERT INTO cr_usuarios VALUES (12,7,'Operador',0,1,NULL),(13,7,'Consulta',0,1,NULL)");
        $db->query("INSERT INTO cr_roles VALUES (1,'Operador',NULL)");
        $db->query("INSERT INTO cr_permisos VALUES (1,'chatbot.usar'),(2,'lecturas.cargar')");
        $db->query('INSERT INTO cr_usuario_roles VALUES (12,1)');
        $db->query('INSERT INTO cr_rol_permisos VALUES (1,1),(1,2)');
        $db->query('INSERT INTO cr_usuario_sucursales VALUES (12,1),(13,1)');
        $db->query("INSERT INTO cr_conversaciones VALUES (3,7,12,'Prueba',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)");
        $db->query("INSERT INTO cr_equipos VALUES (10,7,1,'CAM-01','AB589ZB',99999,'120.5','ACTIVO',NULL)");

        require_once APPPATH . 'Database/Migrations/2026-12-17-120000_CreateChatbotConfirmations.php';
        require_once APPPATH . 'Database/Migrations/2026-12-17-235500_CreateChatbotRequestLimits.php';
        (new CreateChatbotConfirmations(Database::forge($db)))->up();
        (new CreateChatbotRequestLimits(Database::forge($db)))->up();

        $this->capabilityState = (object) ['executed' => 0, 'keys' => []];
        $service = $this->confirmationService();
        Services::injectMock('chatConfirmation', $service);
        Services::injectMock('processMessage', $this->processHandler($service));
        $this->withSession(['usuario_id' => 12]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $forge = Database::forge($this->database);
            foreach ([
                'chatbot_confirmaciones', 'chatbot_limites', 'auditoria', 'lecturas_equipo', 'equipos',
                'mensajes', 'conversaciones', 'usuario_sucursales', 'rol_permisos', 'usuario_roles',
                'permisos', 'roles', 'usuarios', 'sucursales', 'empresas',
            ] as $name) {
                $forge->dropTable($name, true);
            }
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }
        parent::tearDown();
    }

    private function submit(string $route, array $input): \CodeIgniter\Test\TestResponse
    {
        return $this->post(self::BASE . $route, $input + [csrf_token() => csrf_hash()]);
    }

    private function proposeReading(int $equipmentId = 10, int $kilometers = 105_000): \CodeIgniter\Test\TestResponse
    {
        /** @var ChatbotHttpFakeProvider $provider */
        $provider = $this->provider;
        $provider->arguments = ['equipment_id' => $equipmentId, 'kilometers' => $kilometers];

        return $this->submit('mensajes', [
            'conversationId' => '3',
            'content' => 'Registrá 105000 km al AB589ZB',
        ]);
    }

    private ChatbotHttpFakeProvider $provider;

    private function capability(): ConfirmableCapability
    {
        $db = $this->database;
        $state = $this->capabilityState;

        return new class ($db, $state) implements ConfirmableCapability {
            public function __construct(private readonly BaseConnection $db, private readonly \stdClass $state)
            {
            }

            public function version(): string
            {
                return '1';
            }

            public function permission(): string
            {
                return 'lecturas.cargar';
            }

            public function preview(ActorContext $actor, int $branchId, array $arguments): array
            {
                $row = $this->db->table('equipos')->where('id', $arguments['equipment_id'])->get()->getRowArray();
                if ($row === null) {
                    throw ConfirmationError::unavailable();
                }

                return [
                    'title' => 'Registrar lectura',
                    'summary' => 'Registrar lectura para ' . $row['codigo'] . ' con odómetro actual ' . $row['km_actual'] . ' km.',
                    'items' => [
                        ['label' => 'Equipo', 'value' => $row['codigo'] . ' (' . $row['patente'] . ')'],
                    ],
                ];
            }

            public function execute(ActorContext $actor, int $branchId, array $arguments, string $idempotencyKey): array
            {
                $this->state->executed++;
                $this->state->keys[] = $idempotencyKey;
                $this->db->table('lecturas_equipo')->insert([
                    'equipo_id' => $arguments['equipment_id'],
                    'idempotency_key' => $idempotencyKey,
                    'created_at' => '2026-12-26 10:30:00',
                ]);

                return [
                    'summary' => 'Lectura registrada: 105.000 km. El odómetro del equipo quedó en 105.000 km.',
                    'reading_id' => 1,
                    'equipment_id' => $arguments['equipment_id'],
                    'current_kilometers' => 105_000,
                    'current_hours' => null,
                    'overdue_plans' => 0,
                ];
            }
        };
    }

    private function confirmationService(): ConfirmationService
    {
        return new ConfirmationService(
            new CodeIgniterConfirmationStore($this->database),
            new CodeIgniterConversationRepository($this->database),
            new CodeIgniterAuditTrail($this->database),
            [RegisterReadingCapability::NAME => $this->capability()],
            600,
            null,
            new CodeIgniterMessageRepository($this->database),
        );
    }

    private function processHandler(ConfirmationService $service): ProcessMessageHandler
    {
        $this->provider = new ChatbotHttpFakeProvider();
        $clock = new ChatbotHttpFixedClock(new DateTimeImmutable('2026-12-26 10:30:00', new DateTimeZone('America/Argentina/Buenos_Aires')));
        $equipment = $this->createStub(\App\Application\Assets\Port\EquipmentRepository::class);
        $coordinator = new \App\Application\MaintenanceCircuit\RegisterReadingAndReevaluate(
            new \App\Application\Measurement\RegisterReadingHandler(
                $equipment,
                $this->createStub(\App\Application\Measurement\Port\ReadingRepository::class),
                $this->createStub(\App\Application\Measurement\Port\UnitOfWork::class),
            ),
            new \App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading(
                $this->createStub(\App\Application\PreventiveMaintenance\Port\PlanMantenimientoRepository::class),
                $this->createStub(\App\Application\PreventiveMaintenance\Port\PreventiveAssetGateway::class),
                $clock,
                new \App\Domain\PreventiveMaintenance\EvaluadorVencimiento(),
                new \App\Application\PreventiveMaintenance\MaterializarAvisoVencido(
                    $this->createStub(\App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository::class),
                ),
                $this->createStub(\App\Application\PreventiveMaintenance\Port\MaintenanceNoticeRepository::class),
            ),
            $this->createStub(\App\Application\MaintenanceCircuit\Port\ReadingPreventiveUnitOfWork::class),
            $clock,
        );
        $capability = new RegisterReadingCapability($equipment, $coordinator, $clock);

        return new ProcessMessageHandler(
            new CodeIgniterMessageRepository($this->database),
            new StaticToolRegistry(),
            $this->provider,
            $this->createStub(ToolExecutor::class),
            $clock,
            new CodeIgniterConversationRepository($this->database),
            registerReadingCapability: $capability,
            writeProposer: new CodeIgniterAgentWriteProposer($this->database, $service),
        );
    }

    public function testProposeConfirmAndReplayPersistOneReadingAndOneAssistantMessage(): void
    {
        $propose = $this->proposeReading();
        $propose->assertStatus(200);
        $payload = json_decode($propose->getJSON(), true, 8, JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['pendingToolCalls']);
        $proposal = $payload['pendingToolCalls'][0];
        self::assertSame('PENDIENTE', $proposal['status']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $proposal['confirmation_id']);
        self::assertStringContainsString('Registrar lectura', $proposal['preview']['summary']);
        $assistant = array_values(array_filter(
            $payload['messages'],
            static fn (array $message): bool => $message['role'] === 'assistant',
        ));
        self::assertSame('Revisá los datos y confirmá para guardar la lectura.', end($assistant)['content']);
        self::assertSame(0, $this->capabilityState->executed);
        self::assertSame(0, $this->database->table('lecturas_equipo')->countAllResults());
        self::assertSame(1, $this->database->table('chatbot_confirmaciones')->countAllResults());

        $tool = $this->database->table('mensajes')->where('role', 'tool')->orderBy('id', 'DESC')->get()->getRowArray();
        self::assertNotNull($tool);
        self::assertStringNotContainsString('confirmation_id', (string) $tool['tool_calls']);
        self::assertStringNotContainsString($proposal['confirmation_id'], (string) $tool['tool_calls']);

        $input = ['confirmation_id' => $proposal['confirmation_id'], 'action' => 'confirm'];
        $confirm = $this->submit('confirmar', $input);
        $confirm->assertStatus(200);
        $decision = json_decode($confirm->getJSON(), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('EJECUTADA', $decision['status']);
        self::assertSame('Lectura registrada: 105.000 km. El odómetro del equipo quedó en 105.000 km.', $decision['result']['summary']);
        self::assertSame(1, $this->capabilityState->executed);
        self::assertSame(1, $this->database->table('lecturas_equipo')->countAllResults());
        $summaryMessage = $this->database->table('mensajes')->where('role', 'assistant')->orderBy('id', 'DESC')->get()->getRowArray();
        self::assertSame($decision['result']['summary'], $summaryMessage['content']);
        $messagesAfterConfirm = $this->database->table('mensajes')->countAllResults();

        $replay = $this->submit('confirmar', $input);
        $replay->assertStatus(200);
        self::assertSame($decision, json_decode($replay->getJSON(), true, 8, JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->capabilityState->executed);
        self::assertSame(1, $this->database->table('lecturas_equipo')->countAllResults());
        self::assertSame($messagesAfterConfirm, $this->database->table('mensajes')->countAllResults());

        $history = $this->get(self::BASE . 'historial?conversationId=3');
        $history->assertStatus(200);
        $historyPayload = json_decode($history->getJSON(), true, 8, JSON_THROW_ON_ERROR);
        $contents = array_column($historyPayload['messages'], 'content');
        self::assertSame(1, count(array_filter(
            $contents,
            static fn (string $content): bool => $content === $decision['result']['summary'],
        )));
    }

    public function testUnknownEquipmentDoesNotProposeOrRevealExistence(): void
    {
        $this->database->query("INSERT INTO cr_sucursales VALUES (2,7,'Norte','B',1,NULL)");
        $this->database->query("INSERT INTO cr_equipos VALUES (11,7,2,'CAM-02','AA111AA',50000,NULL,'ACTIVO',NULL)");
        $this->database->query("INSERT INTO cr_empresas VALUES (8,1,1,NULL)");
        $this->database->query("INSERT INTO cr_equipos VALUES (12,8,1,'AJENO-01','ZZ999ZZ',70000,NULL,'ACTIVO',NULL)");

        foreach ([99, 11, 12] as $equipmentId) {
            $response = $this->proposeReading($equipmentId, 105_000);
            $response->assertStatus(200);
            $payload = json_decode($response->getJSON(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame([], $payload['pendingToolCalls'], 'Equipo ' . $equipmentId);
            $assistant = array_values(array_filter(
                $payload['messages'],
                static fn (array $message): bool => $message['role'] === 'assistant',
            ));
            self::assertSame('No encontré ese equipo entre los que podés usar.', end($assistant)['content']);
            self::assertStringNotContainsString('CAM-02', end($assistant)['content']);
            self::assertStringNotContainsString('AJENO-01', end($assistant)['content']);
        }
        self::assertSame(0, $this->database->table('chatbot_confirmaciones')->countAllResults());
        self::assertSame(0, $this->capabilityState->executed);
    }

    public function testConfirmReturns403AfterPermissionRevoked(): void
    {
        $propose = $this->proposeReading();
        $proposal = json_decode($propose->getJSON(), true, 8, JSON_THROW_ON_ERROR)['pendingToolCalls'][0];
        $this->database->table('rol_permisos')->where('permiso_id', 2)->delete();

        $response = $this->submit('confirmar', ['confirmation_id' => $proposal['confirmation_id'], 'action' => 'confirm']);

        $response->assertStatus(403);
        self::assertSame(0, $this->capabilityState->executed);
        self::assertSame(0, $this->database->table('lecturas_equipo')->countAllResults());
    }

    public function testConfirmUnknownProposalReturns404(): void
    {
        $response = $this->submit('confirmar', ['confirmation_id' => str_repeat('b', 64), 'action' => 'confirm']);

        $response->assertStatus(404);
        self::assertSame(0, $this->capabilityState->executed);
    }

    public function testChangedEquipmentBetweenPreviewAndConfirmationReturns409(): void
    {
        $propose = $this->proposeReading();
        $proposal = json_decode($propose->getJSON(), true, 8, JSON_THROW_ON_ERROR)['pendingToolCalls'][0];
        $this->database->table('equipos')->where('id', 10)->update(['km_actual' => 100_000]);

        $response = $this->submit('confirmar', ['confirmation_id' => $proposal['confirmation_id'], 'action' => 'confirm']);

        $response->assertStatus(409);
        self::assertSame(0, $this->capabilityState->executed);
        self::assertSame(0, $this->database->table('lecturas_equipo')->countAllResults());
        self::assertSame('PENDIENTE', $this->database->table('chatbot_confirmaciones')
            ->where('confirmation_id', $proposal['confirmation_id'])->get()->getRow()->estado);
    }
}

final class ChatbotHttpFakeProvider implements AIProvider
{
    /** @var array<string, mixed> */
    public array $arguments = ['equipment_id' => 10, 'kilometers' => 105_000];

    public function sendMessage(array $messages, array $tools = []): AIResponse
    {
        return new AIResponse('', [[
            'id' => 'write_1',
            'name' => RegisterReadingCapability::NAME,
            'arguments' => $this->arguments,
        ]]);
    }

    public function sendMessageStreaming(array $messages, array $tools = [], ?callable $onChunk = null): AIResponse
    {
        return $this->sendMessage($messages, $tools);
    }
}

final class ChatbotHttpFixedClock implements ChatClock, \App\Application\Measurement\Port\Clock, \App\Application\PreventiveMaintenance\Port\Clock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
