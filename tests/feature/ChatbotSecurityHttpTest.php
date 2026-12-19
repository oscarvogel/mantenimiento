<?php

declare(strict_types=1);

use App\Application\Audit\Port\AuditTrail;
use App\Application\Chatbot\Confirmation\ConfirmableCapability;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Chatbot\Port\ChatClock;
use App\Application\Identity\ActorContext;
use App\Database\Migrations\CreateChatbotConfirmations;
use App\Database\Migrations\CreateChatbotRequestLimits;
use App\Infrastructure\Chatbot\ChatRequestLimiter;
use App\Infrastructure\Chatbot\Confirmation\CodeIgniterConfirmationStore;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;

final class ChatbotSecurityHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private BaseConnection $database;
    private string $originalPrefix;
    private const BASE = 'mantenimiento/chatbot/';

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
        $db->setPrefix('p0_');
        $schema = [
            'empresas' => 'id INTEGER PRIMARY KEY, estado INTEGER, ia_habilitada INTEGER, deleted_at DATETIME',
            'sucursales' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, codigo TEXT, estado INTEGER, deleted_at DATETIME, UNIQUE(empresa_id,id)',
            'usuarios' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, es_superadmin INTEGER, activo INTEGER, deleted_at DATETIME',
            'roles' => 'id INTEGER PRIMARY KEY, nombre TEXT, descripcion TEXT',
            'permisos' => 'id INTEGER PRIMARY KEY, clave TEXT',
            'usuario_roles' => 'usuario_id INTEGER, rol_id INTEGER',
            'rol_permisos' => 'rol_id INTEGER, permiso_id INTEGER',
            'usuario_sucursales' => 'usuario_id INTEGER, sucursal_id INTEGER',
            'mensajes' => 'id INTEGER PRIMARY KEY, conversacion_id INTEGER, role TEXT, content TEXT, tool_calls TEXT, tool_call_id TEXT, tokens_used INTEGER, created_at DATETIME',
            'conversaciones' => 'id INTEGER PRIMARY KEY, empresa_id INTEGER, usuario_id INTEGER, titulo TEXT, created_at DATETIME, updated_at DATETIME',
        ];
        foreach ($schema as $name => $fields) {
            $db->query("CREATE TABLE p0_{$name} ({$fields})");
        }
        $db->query('INSERT INTO p0_empresas VALUES (7, 1, 1, NULL)');
        $db->query("INSERT INTO p0_sucursales VALUES (1, 7, 'Base', 'A', 1, NULL)");
        $db->query("INSERT INTO p0_usuarios VALUES (12,7,'Operador',0,1,NULL),(13,7,'Consulta',0,1,NULL)");
        $db->query("INSERT INTO p0_roles VALUES (1,'Operador',NULL)");
        $db->query("INSERT INTO p0_permisos VALUES (1,'chatbot.usar'),(2,'prueba.editar')");
        $db->query('INSERT INTO p0_usuario_roles VALUES (12,1)');
        $db->query('INSERT INTO p0_rol_permisos VALUES (1,1),(1,2)');
        $db->query('INSERT INTO p0_usuario_sucursales VALUES (12,1),(13,1)');
        $db->query('INSERT INTO p0_conversaciones VALUES (3,7,12,NULL,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');
        require_once APPPATH . 'Database/Migrations/2026-12-17-120000_CreateChatbotConfirmations.php';
        require_once APPPATH . 'Database/Migrations/2026-12-17-235500_CreateChatbotRequestLimits.php';
        (new CreateChatbotConfirmations(Database::forge($db)))->up();
        (new CreateChatbotRequestLimits(Database::forge($db)))->up();
        require_once APPPATH . 'Database/Migrations/2026-12-18-120200_CreateChatbotDrafts.php';
        require_once APPPATH . 'Database/Migrations/2026-12-18-120300_CreateChatbotUsage.php';
        (new \App\Database\Migrations\CreateChatbotDrafts(Database::forge($db)))->up();
        (new \App\Database\Migrations\CreateChatbotUsage(Database::forge($db)))->up();
        $this->withSession(['usuario_id' => 12]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $forge = Database::forge($this->database);
            foreach (['chatbot_borradores', 'chatbot_consumo', 'chatbot_confirmaciones','chatbot_limites','mensajes','conversaciones','usuario_sucursales',
                'rol_permisos','usuario_roles','permisos','roles','usuarios','sucursales','empresas'] as $name) {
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

    public function testLegacyFieldsAreRejectedBeforeAnyToolOrProviderCall(): void
    {
        foreach (['mensajes', 'mensajes/stream', 'confirmar'] as $route) {
            foreach (['toolCalls', 'confirmedToolCalls', 'arguments', 'name'] as $field) {
                $payload = $route === 'confirmar' ? ['confirmation_id' => str_repeat('a', 64)]
                    : ['conversationId' => '3', 'content' => 'Consulta'];
                $this->submit($route, $payload + [$field => '[]'])->assertStatus(422);
            }
        }
        $this->submit('mensajes', ['conversationId' => '3', 'content' => str_repeat('a', 16001)])->assertStatus(422);
        self::assertSame(0, $this->database->table('chatbot_confirmaciones')->countAllResults());
    }

    public function testHistoryShowsLatestPageInChronologicalOrderWithoutInternalMessages(): void
    {
        $repo = new \App\Infrastructure\Chatbot\Persistence\CodeIgniterMessageRepository($this->database);
        $repo->append(\App\Domain\Chatbot\Message::user(3, 'Primera consulta'));
        $repo->append(\App\Domain\Chatbot\Message::user(3, 'Última consulta'));
        $repo->append(\App\Domain\Chatbot\Message::system(3, 'Interno'));
        $repo->append(\App\Domain\Chatbot\Message::assistant(3, 'Respuesta'));
        $response = $this->get(self::BASE . 'historial?conversationId=3&limit=3');
        $response->assertStatus(200);
        $data = json_decode($response->getJSON(), true);
        self::assertSame(['Última consulta', 'Respuesta'], array_column($data['messages'], 'content'));
    }

    public function testWorkspaceRequiresBothCompanyAccessAndRollout(): void
    {
        Services::injectMock('platformModuleCatalog', new \App\Application\Platform\GetPlatformModuleCatalog());
        $this->get(self::BASE . 'espacio')->assertStatus(403);
        $this->submit('borradores', [])->assertStatus(403);
        $this->get(self::BASE . 'consumo')->assertStatus(403);
        $this->enableWorkspace();
        $this->database->table('empresas')->where('id', 7)->update(['ia_habilitada' => 0]);
        $this->get(self::BASE . 'espacio')->assertStatus(403);
    }

    private function enableWorkspace(): void
    {
        Services::injectMock('platformModuleCatalog', new \App\Application\Platform\GetPlatformModuleCatalog(
            static fn (int $id) => $id === 7,
        ));
    }

    public function testOnlyOwnerCanRenameWithoutReplacingMessages(): void
    {
        $this->enableWorkspace();
        $route = 'conversaciones/nombre';
        $fields = ['conversationId' => '3', 'title' => '  Flota norte  '];
        $this->submit($route, $fields)->assertStatus(200);
        $this->submit($route, $fields)->assertStatus(200);
        foreach (['   ', str_repeat('a', 101), "a\nb", ['x']] as $value) {
            $this->submit($route, ['title' => $value] + $fields)->assertStatus(422);
        }
        $table = $this->database->table('conversaciones');
        $table->where('id', 3)->update(['usuario_id' => 13]);
        $this->submit($route, ['title' => 'Otro'] + $fields)->assertStatus(422);
        $table->where('id', 3)->update(['usuario_id' => 12, 'empresa_id' => 8]);
        $this->submit($route, ['title' => 'Ajeno'] + $fields)->assertStatus(422);
        self::assertSame('Flota norte', $table->where('id', 3)->get()->getRow()->titulo);
    }

    public function testDraftLifecycleAndOptimisticLock(): void
    {
        $this->enableWorkspace();
        $draft = ['conversationId' => '3', 'state' => 'borrador', 'content' => 'Consultar la flota'];
        $this->submit('borradores', $draft)->assertStatus(200);
        $response = $this->get(self::BASE . 'espacio');
        $response->assertStatus(200);
        $data = json_decode($response->getJSON(), true);
        self::assertCount(1, $data['drafts']);
        self::assertSame('Consultar la flota', $data['drafts'][0]['contenido']);
        $draft['id'] = $data['drafts'][0]['id'];
        $draft['revision'] = 1;
        $draft['state'] = 'pendiente';
        $this->submit('borradores', $draft)->assertStatus(200);
        $this->submit('borradores', $draft)->assertStatus(422);
        $draft['revision'] = 2;
        $draft['state'] = 'archivado';
        $this->submit('borradores', $draft)->assertStatus(200);
        self::assertSame([], json_decode($this->get(self::BASE . 'espacio')->getJSON(), true)['drafts']);
        self::assertSame(1, $this->database->table('chatbot_borradores')->countAllResults());
    }

    public function testPrivateWorkspaceExcludesOtherOwnersAndSecrets(): void
    {
        $this->enableWorkspace();
        $this->database->table('conversaciones')->where('id', 3)->update(['usuario_id' => 13]);
        $this->submit('borradores', ['conversationId' => 3, 'content' => 'Hola', 'state' => 'pendiente'])->assertStatus(422);
        self::assertSame([], json_decode($this->get(self::BASE . 'espacio')->getJSON(), true)['conversations']);
        $response = $this->get(self::BASE . 'consumo');
        $response->assertStatus(403);
        self::assertStringContainsString('Solo un administrador', $response->getJSON());
        self::assertArrayNotHasKey('apiKey', json_decode($response->getJSON(), true));
        $this->submit('resolver', ['type' => 'equipo', 'query' => '#123'])->assertStatus(422);
        $this->submit('mensajes', ['conversationId' => 3, 'content' => 'Hola', 'screen' => 'https://example.com'])->assertStatus(422);
    }

    public function testCannotGuessAProposal(): void
    {
        $this->submit('confirmar', ['confirmation_id' => str_repeat('a', 64)])->assertStatus(404);
    }

    public function testServerAuthorizesEveryRetryAndReturnsStoredResult(): void
    {
        $capability = $this->createMock(ConfirmableCapability::class);
        $capability->method('version')->willReturn('1');
        $capability->method('permission')->willReturn('prueba.editar');
        $capability->method('preview')->willReturn(['summary' => 'Prueba sin efectos operativos']);
        $capability->expects(self::once())->method('execute')->willReturn(['summary' => 'Hecho']);
        $service = new ConfirmationService(
            new CodeIgniterConfirmationStore($this->database),
            new CodeIgniterConversationRepository($this->database),
            $this->createStub(AuditTrail::class),
            ['prueba' => $capability],
        );
        Services::injectMock('chatConfirmation', $service);
        $actor = new ActorContext(12, 7, false, false, [], ['chatbot.usar', 'prueba.editar'], [1]);
        $proposal = $service->propose($actor, 3, 1, 'prueba', ['valor' => 20]);
        $input = ['confirmation_id' => $proposal['confirmation_id'], 'action' => 'confirm'];
        $this->submit('confirmar', $input + ['valor' => 21])->assertStatus(422);
        for ($i = 0; $i < 2; $i++) {
            $response = $this->submit('confirmar', $input);
            $response->assertStatus(200);
            $payload = json_decode($response->getJSON(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame('EJECUTADA', $payload['status']);
            self::assertSame(['summary' => 'Hecho'], $payload['result']);
            self::assertArrayNotHasKey('argumentos', $payload);
        }
        $this->database->table('rol_permisos')->where('permiso_id', 2)->delete();
        $this->submit('confirmar', $input)->assertStatus(403);
    }

    public function testOtherUsersHistoryIsNotExposed(): void
    {
        $this->database->table('conversaciones')->where('id', 3)->update(['usuario_id' => 13]);
        $this->get(self::BASE . 'historial?conversationId=3')->assertStatus(404);
    }

    public function testDisabledCompanyIsForbidden(): void
    {
        $this->database->table('empresas')->where('id', 7)->update(['ia_habilitada' => 0]);
        $this->submit('confirmar', [])->assertStatus(403);
    }

    public function testMissingPermissionIsForbidden(): void
    {
        $this->withSession(['usuario_id' => 13]);
        $this->submit('confirmar', [])->assertStatus(403);
    }

    public function testCsrfIsRequired(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->post(self::BASE . 'confirmar', ['confirmation_id' => str_repeat('a', 64)]);
    }

    public function testCancelledConfirmationCannotExecute(): void
    {
        $capability = $this->createMock(ConfirmableCapability::class);
        $capability->method('version')->willReturn('1');
        $capability->method('permission')->willReturn('prueba.editar');
        $capability->method('preview')->willReturn(['valor' => 20]);
        $capability->expects(self::never())->method('execute');
        $service = new ConfirmationService(
            new CodeIgniterConfirmationStore($this->database),
            new CodeIgniterConversationRepository($this->database),
            $this->createStub(AuditTrail::class),
            ['prueba' => $capability],
        );
        Services::injectMock('chatConfirmation', $service);
        $actor = new ActorContext(12, 7, false, false, [], ['chatbot.usar', 'prueba.editar'], [1]);
        $proposal = $service->propose($actor, 3, 1, 'prueba', ['valor' => 20]);
        $input = ['confirmation_id' => $proposal['confirmation_id']];
        $this->submit('confirmar', $input + ['action' => 'cancel'])->assertStatus(200);
        $this->submit('confirmar', $input)->assertStatus(409);
    }

    public function testRateLimitIsSharedAcrossEndpointsAndResetsNextMinute(): void
    {
        $now = new DateTimeImmutable('2026-12-18 12:00:00');
        $clock = $this->createStub(ChatClock::class);
        $clock->method('now')->willReturnCallback(static function () use (&$now) { return $now; });
        $limiter = new ChatRequestLimiter($this->database, $clock, 1, 2);
        Services::injectMock('chatRequestLimiter', $limiter);
        $this->submit('mensajes', [])->assertStatus(422);
        $this->submit('confirmar', [])->assertStatus(429);
        self::assertTrue($limiter->allow(new ActorContext(13, 7, false, true, [], [], [])));
        self::assertFalse($limiter->allow(new ActorContext(14, 7, false, true, [], [], [])));
        self::assertTrue($limiter->allow(new ActorContext(14, 8, false, true, [], [], [])));
        $now = $now->modify('+1 minute');
        $this->submit('confirmar', [])->assertStatus(422);
    }
}
