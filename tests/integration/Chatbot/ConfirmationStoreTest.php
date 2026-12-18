<?php

declare(strict_types=1);

use App\Application\Audit\Port\AuditTrail;
use App\Application\Chatbot\Confirmation\ConfirmableCapability;
use App\Application\Chatbot\Confirmation\ConfirmationError;
use App\Application\Chatbot\Confirmation\ConfirmationService;
use App\Application\Identity\ActorContext;
use App\Database\Migrations\CreateChatbotConfirmations;
use App\Infrastructure\Audit\CodeIgniterAuditTrail;
use App\Infrastructure\Chatbot\Confirmation\CodeIgniterConfirmationStore;
use App\Infrastructure\Chatbot\Persistence\CodeIgniterConversationRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ConfirmationStoreTest extends TestCase
{
    private function fixture(BaseConnection $db): void
    {
        $prefix = $db->getPrefix();
        $engine = $db->DBDriver === 'MySQLi' ? ' ENGINE=InnoDB' : '';
        $tables = [
            'empresas' => 'id INT UNSIGNED PRIMARY KEY, estado TINYINT, ia_habilitada TINYINT DEFAULT 1, deleted_at DATETIME NULL',
            'usuarios' => 'id INT UNSIGNED PRIMARY KEY, empresa_id INT UNSIGNED, activo TINYINT, es_superadmin TINYINT DEFAULT 0, deleted_at DATETIME NULL',
            'sucursales' => 'id INT UNSIGNED PRIMARY KEY, empresa_id INT UNSIGNED, estado TINYINT,
                deleted_at DATETIME NULL, UNIQUE (empresa_id, id)',
            'conversaciones' => 'id INT UNSIGNED PRIMARY KEY, usuario_id INT UNSIGNED, empresa_id INT UNSIGNED,
                titulo VARCHAR(255), created_at DATETIME, updated_at DATETIME',
            'efectos' => 'clave CHAR(64) NOT NULL',
        ];
        foreach ($tables as $table => $columns) {
            $db->query("CREATE TABLE {$prefix}{$table} ({$columns}){$engine}");
        }
        $db->table('empresas')->insert(['id' => 5, 'estado' => 1]);
        $db->table('usuarios')->insert(['id' => 1, 'empresa_id' => 5, 'activo' => 1]);
        $db->table('sucursales')->insert(['id' => 2, 'empresa_id' => 5, 'estado' => 1]);
        $db->table('conversaciones')->insert([
            'id' => 3, 'usuario_id' => 1, 'empresa_id' => 5, 'titulo' => 'Prueba',
            'created_at' => '2026-12-17 08:00:00', 'updated_at' => '2026-12-17 08:00:00',
        ]);
        require_once APPPATH . 'Database/Migrations/2026-12-17-120000_CreateChatbotConfirmations.php';
        (new CreateChatbotConfirmations(Database::forge($db)))->up();
    }

    private function sqlite(): BaseConnection
    {
        if (! extension_loaded('sqlite3')) {
            self::markTestSkipped('Se requiere sqlite3.');
        }

        $db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => false,
            'foreignKeys' => true,
        ], false);
        $this->fixture($db);
        // La migración original usa nombres de FK que SQLite no soporta.
        $db->query('CREATE TABLE auditoria (
            id INTEGER PRIMARY KEY, empresa_id INT, sucursal_id INT, actor_usuario_id INT,
            actor_empresa_id INT, alcance VARCHAR(20), accion VARCHAR(100), entidad VARCHAR(100),
            entidad_id VARCHAR(64), valores_anteriores LONGTEXT, valores_nuevos LONGTEXT,
            motivo VARCHAR(255), ip VARCHAR(45), user_agent VARCHAR(255), request_id CHAR(36),
            fecha DATETIME, created_at DATETIME
        )');

        return $db;
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, true, [], ['chatbot.usar', 'prueba.editar'], []);
    }

    private function service(BaseConnection $db, ?Closure $duringExecution = null, ?AuditTrail $audit = null): ConfirmationService
    {
        $capability = $this->createStub(ConfirmableCapability::class);
        $capability->method('version')->willReturn('1');
        $capability->method('permission')->willReturn('prueba.editar');
        $capability->method('preview')->willReturn(['valor' => 20]);
        $capability->method('execute')->willReturnCallback(static function ($actor, $branch, $args, $key) use ($db, $duringExecution) {
            $db->table('efectos')->insert(['clave' => $key]);
            if ($duringExecution !== null) {
                $duringExecution();
            }

            return ['valor' => 20];
        });

        return new ConfirmationService(
            new CodeIgniterConfirmationStore($db),
            new CodeIgniterConversationRepository($db),
            $audit ?? new CodeIgniterAuditTrail($db),
            ['prueba' => $capability],
        );
    }

    public function testOnlyOwnerCanLockAndInactiveBranchCannotExecute(): void
    {
        $db = $this->sqlite();
        $service = $this->service($db);
        $id = $service->propose($this->actor(), 3, 2, 'prueba', ['valor' => 20])['confirmation_id'];
        $store = new CodeIgniterConfirmationStore($db);
        self::assertNull($store->transaction(fn () => $store->lock($id, 5, 9)));
        self::assertNull($store->transaction(fn () => $store->lock($id, 9, 1)));
        $db->table('sucursales')->where('id', 2)->update(['estado' => 0]);
        try {
            $service->decide($this->actor(), $id);
            self::fail('La baja de la sucursal debe invalidar el acceso.');
        } catch (ConfirmationError $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame(0, $db->table('efectos')->countAllResults());
    }

    public function testAuditFailureRollsBackExecutionAndReplayReturnsStoredResult(): void
    {
        $db = $this->sqlite();
        $service = $this->service($db);
        $id = $service->propose($this->actor(), 3, 2, 'prueba', ['valor' => 20])['confirmation_id'];
        $db->query("CREATE TRIGGER fail_result BEFORE INSERT ON auditoria
            WHEN (SELECT COUNT(*) FROM efectos) > 0 BEGIN SELECT RAISE(ABORT, 'audit failure'); END");
        try {
            $service->decide($this->actor(), $id);
            self::fail('Se esperaba rollback al fallar la auditoría.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('auditoría', $e->getMessage());
        }
        self::assertSame(0, $db->table('efectos')->countAllResults());
        self::assertSame(1, $db->table('auditoria')->countAllResults());
        self::assertSame('PENDIENTE', $db->table('chatbot_confirmaciones')->get()->getRowArray()['estado']);

        $db->resetTransStatus();
        $db->query('DROP TRIGGER fail_result');
        $result = $service->decide($this->actor(), $id);
        self::assertSame('EJECUTADA', $result['status']);
        self::assertSame($result, $service->decide($this->actor(), $id));
        self::assertSame(1, $db->table('efectos')->countAllResults());
        self::assertSame(4, $db->table('auditoria')->countAllResults());
    }

    public function testDuplicateExecutionKeyIsRejectedByDatabase(): void
    {
        $db = $this->sqlite();
        $this->service($db)->propose($this->actor(), 3, 2, 'prueba', ['valor' => 20]);
        $copy = $db->table('chatbot_confirmaciones')->get()->getRowArray();
        $copy['confirmation_id'] = bin2hex(random_bytes(32));
        self::assertFalse($db->table('chatbot_confirmaciones')->insert($copy));
        self::assertSame(1, $db->table('chatbot_confirmaciones')->countAllResults());
    }

    public function testMariaDbOverlappingConfirmationsExecuteOnce(): void
    {
        $name = getenv('CHATBOT_TEST_DB');
        if (! $name) {
            self::markTestSkipped('Requiere base MariaDB exclusiva de pruebas CHATBOT_TEST_DB.');
        }
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9_]+_test$/D', $name);
        $prefix = 'qa' . bin2hex(random_bytes(4)) . '_';
        $config = [
            'DBDriver' => 'MySQLi', 'DBDebug' => false, 'DBPrefix' => $prefix,
            'hostname' => getenv('CHATBOT_TEST_HOST'), 'port' => (int) (getenv('CHATBOT_TEST_PORT') ?: 3306),
            'username' => getenv('CHATBOT_TEST_USER'), 'password' => getenv('CHATBOT_TEST_PASSWORD'),
            'database' => $name,
        ];
        $first = Database::connect($config, false);
        $second = Database::connect($config, false);
        try {
            $this->fixture($first);
            $second->query('SET SESSION innodb_lock_wait_timeout = 1');
            $audit = $this->createStub(AuditTrail::class);
            $competitor = $this->service($second, audit: $audit);
            $id = $competitor->propose($this->actor(), 3, 2, 'prueba', ['valor' => 20])['confirmation_id'];
            $winner = $this->service($first, function () use ($competitor, $id) {
                try {
                    $competitor->decide($this->actor(), $id);
                    self::fail('La segunda sesión no esperó el bloqueo de la primera.');
                } catch (RuntimeException $e) {
                    self::assertSame(1205, $e->getCode(), 'Se esperaba un timeout de bloqueo InnoDB.');
                }
            }, $audit);
            $result = $winner->decide($this->actor(), $id);
            $second->resetTransStatus();
            self::assertSame($result, $competitor->decide($this->actor(), $id));
            self::assertSame(1, $first->table('efectos')->countAllResults());
        } finally {
            $second->close();
            foreach (['chatbot_confirmaciones', 'efectos', 'conversaciones', 'sucursales', 'usuarios', 'empresas'] as $table) {
                $first->query("DROP TABLE IF EXISTS {$prefix}{$table}");
            }
            $first->close();
        }
    }
}
