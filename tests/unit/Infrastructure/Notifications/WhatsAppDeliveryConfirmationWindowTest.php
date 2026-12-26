<?php

declare(strict_types=1);

use App\Infrastructure\Notifications\CodeIgniterAutomationOverviewReader;
use App\Infrastructure\Notifications\CodeIgniterWhatsAppNotificationDeliveryQueue;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\FakeGlobalNotificationSettingsStore;
use Tests\Support\Notifications\FixedNotificationClock;
use Tests\Support\Notifications\RecordingWhatsAppGateway;

/**
 * Plazo de confirmación de 7 días sobre la cola real y el lector del panel.
 *
 * Las entregas PENDIENTE_CONFIRMACION antiguas dejan de consultarse y de
 * contarse como pendientes, pero conservan su estado.
 */
final class WhatsAppDeliveryConfirmationWindowTest extends TestCase
{
    private BaseConnection $database;

    private FixedNotificationClock $clock;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La ventana de confirmación de WhatsApp requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->clock = new FixedNotificationClock(new DateTimeImmutable('2026-12-26 12:00:00'));
        $this->createSchema();

        $this->database->table('empresas')->insert([
            'id' => 5,
            'deleted_at' => null,
            'informe_diario_habilitado' => 0,
            'informe_diario_hora' => '07:00',
            'informe_semanal_habilitado' => 0,
            'informe_semanal_dia' => 1,
            'informe_semanal_hora' => '07:00',
            'informe_lecturas_whatsapp_habilitado' => 0,
            'informe_lecturas_hora' => '08:00',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        parent::tearDown();
    }

    public function testAwaitingConfirmationUsesSevenDayWindowAndCreatedAtFallback(): void
    {
        $this->insertDelivery([
            'id' => 1, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => 'm1',
            'updated_at' => '2026-12-20 12:00:00', // 6 días: entra
            'created_at' => '2026-12-20 11:00:00',
        ]);
        $this->insertDelivery([
            'id' => 2, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => 'm2',
            'updated_at' => '2026-12-19 12:00:00', // 7 días exactos: entra
            'created_at' => '2026-12-19 11:00:00',
        ]);
        $this->insertDelivery([
            'id' => 3, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => 'm3',
            'updated_at' => '2026-12-19 11:59:59', // 7 días y 1 segundo: no entra
            'created_at' => '2026-12-19 11:59:58',
        ]);
        $this->insertDelivery([
            'id' => 4, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => 'm4',
            'updated_at' => null, 'created_at' => '2026-12-20 12:00:00', // usa created_at: entra
        ]);
        $this->insertDelivery([
            'id' => 5, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => 'm5',
            'updated_at' => null, 'created_at' => '2026-12-19 11:59:59', // usa created_at: no entra
        ]);
        $this->insertDelivery([
            'id' => 6, 'estado' => 'PENDIENTE_CONFIRMACION', 'gateway_message_id' => null,
            'updated_at' => '2026-12-25 12:00:00',
        ]);
        $this->insertDelivery([
            'id' => 7, 'estado' => 'ACEPTADA', 'gateway_message_id' => 'm7',
            'updated_at' => '2026-12-25 12:00:00',
        ]);

        $rows = $this->queue()->awaitingConfirmation(10);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);

        sort($ids);
        self::assertSame([1, 2, 4], $ids);

        $ordered = array_column($rows, 'id');
        self::assertSame([2, 1], array_values(array_filter(
            array_map('intval', $ordered),
            static fn (int $id): bool => in_array($id, [1, 2], true),
        )), 'Conserva el orden por updated_at ascendente.');
    }

    public function testHundredOldRowsDoNotHideARecentConfirmation(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $this->insertDelivery([
                'id' => $i,
                'estado' => 'PENDIENTE_CONFIRMACION',
                'gateway_message_id' => 'old-' . $i,
                'updated_at' => '2026-11-01 10:00:00',
                'created_at' => '2026-11-01 10:00:00',
            ]);
        }
        $this->insertDelivery([
            'id' => 101,
            'estado' => 'PENDIENTE_CONFIRMACION',
            'gateway_message_id' => 'recent',
            'updated_at' => '2026-12-25 12:00:00',
            'created_at' => '2026-12-25 12:00:00',
        ]);

        $rows = $this->queue()->awaitingConfirmation(1);

        self::assertCount(1, $rows);
        self::assertSame(101, (int) $rows[0]['id']);
    }

    public function testRepairedOldRowIsNotConsultedNorSentByDue(): void
    {
        $this->insertDelivery([
            'id' => 1,
            'estado' => 'PENDIENTE_CONFIRMACION',
            'tipo_evento' => 'usuario.resumen_diario',
            'gateway_message_id' => 'reparado',
            'created_at' => '2026-11-01 10:00:00',
            'updated_at' => '2026-11-01 10:05:00',
        ]);
        $before = $this->database->table('notificacion_whatsapp_entregas')->where('id', 1)->get()->getRowArray();

        $queue = $this->queue();

        self::assertSame([], $queue->awaitingConfirmation(10));
        self::assertSame([], $queue->due(10));

        $after = $this->database->table('notificacion_whatsapp_entregas')->where('id', 1)->get()->getRowArray();
        self::assertSame($before, $after, 'La fila reparada y vieja conserva su estado y sus columnas.');
    }

    public function testPanelCountsOnlyConfirmationsWithinTheWindow(): void
    {
        $type = 'equipo.resumen_vencimientos';
        $rows = [
            ['id' => 1, 'estado' => 'PENDIENTE_CONFIRMACION', 'updated_at' => '2026-12-19 11:59:59', 'created_at' => '2026-12-19 11:59:59'],
            ['id' => 2, 'estado' => 'PENDIENTE_CONFIRMACION', 'updated_at' => '2026-12-19 12:00:00', 'created_at' => '2026-12-19 11:00:00'],
            ['id' => 3, 'estado' => 'PENDIENTE_CONFIRMACION', 'updated_at' => '2026-12-25 12:00:00', 'created_at' => '2026-12-25 11:00:00'],
            ['id' => 4, 'estado' => 'PENDIENTE_CONFIRMACION', 'updated_at' => null, 'created_at' => '2026-12-19 11:59:59'],
            ['id' => 5, 'estado' => 'PENDIENTE_CONFIRMACION', 'updated_at' => null, 'created_at' => '2026-12-19 12:00:00'],
            ['id' => 6, 'estado' => 'FALLIDA', 'updated_at' => '2026-12-25 12:00:00', 'created_at' => '2026-12-25 11:00:00'],
            ['id' => 7, 'estado' => 'PENDIENTE', 'updated_at' => '2026-12-25 12:00:00', 'created_at' => '2026-12-25 11:00:00'],
            ['id' => 8, 'estado' => 'ACEPTADA', 'updated_at' => '2026-12-25 13:00:00', 'created_at' => '2026-12-25 11:00:00', 'enviada_en' => '2026-12-25 13:00:00'],
        ];
        foreach ($rows as $row) {
            $this->insertDelivery($row + [
                'empresa_id' => 5,
                'tipo_evento' => $type,
                'gateway_message_id' => $row['estado'] === 'PENDIENTE_CONFIRMACION' ? 'msg-' . $row['id'] : null,
            ]);
        }

        $overview = (new CodeIgniterAutomationOverviewReader($this->database, $this->clock))->forCompany(5, null);

        self::assertSame(4, $overview['deliveries']['whatsapp']['pending']);
        self::assertSame(1, $overview['deliveries']['whatsapp']['failed']);
        self::assertSame(1, $overview['deliveries']['whatsapp']['sent']);
        self::assertSame('2026-12-25 13:00:00', $overview['deliveries']['whatsapp']['lastActivityAt']);

        $preventive = $this->process($overview, 'preventive-alerts');
        self::assertSame(4, $preventive['pending']);
        self::assertSame(1, $preventive['failed']);
        self::assertSame(1, $preventive['sent']);
        self::assertSame('2026-12-25 13:00:00', $preventive['lastRunAt']);
    }

    private function queue(): CodeIgniterWhatsAppNotificationDeliveryQueue
    {
        return new CodeIgniterWhatsAppNotificationDeliveryQueue(
            $this->clock,
            new RecordingWhatsAppGateway(),
            new FakeGlobalNotificationSettingsStore(['whatsapp_pilot_enabled' => false]),
            $this->database,
        );
    }

    /** @param array<string,mixed> $overrides */
    private function insertDelivery(array $overrides): void
    {
        $this->database->table('notificacion_whatsapp_entregas')->insert(array_merge([
            'empresa_id' => 5,
            'equipo_id' => null,
            'empleado_id' => null,
            'usuario_id' => null,
            'tipo_evento' => 'equipo.resumen_vencimientos',
            'clave_entrega' => 'clave:' . ($overrides['id'] ?? uniqid('', true)),
            'external_ref' => 'ref:' . ($overrides['id'] ?? uniqid('', true)),
            'telefono' => '+5491100000000',
            'instance_id' => 'default',
            'mensaje' => 'mensaje',
            'estado' => 'PENDIENTE_CONFIRMACION',
            'intentos' => 0,
            'proximo_intento' => null,
            'enviada_en' => null,
            'ultimo_error' => null,
            'gateway_message_id' => 'msg',
            'gateway_status' => 'queued',
            'created_at' => '2026-12-26 10:00:00',
            'updated_at' => '2026-12-26 10:00:00',
        ], $overrides));
    }

    /** @param array{processes:list<array<string,mixed>>} $overview */
    private function process(array $overview, string $key): array
    {
        foreach ($overview['processes'] as $process) {
            if ($process['key'] === $key) {
                return $process;
            }
        }

        self::fail('Falta el proceso ' . $key);
    }

    private function createSchema(): void
    {
        $statements = [
            'CREATE TABLE empresas (
                id INTEGER PRIMARY KEY, deleted_at TEXT NULL,
                informe_diario_habilitado INTEGER DEFAULT 0, informe_diario_hora TEXT DEFAULT "07:00",
                informe_semanal_habilitado INTEGER DEFAULT 0, informe_semanal_dia INTEGER DEFAULT 1,
                informe_semanal_hora TEXT DEFAULT "07:00",
                informe_lecturas_whatsapp_habilitado INTEGER DEFAULT 0, informe_lecturas_hora TEXT DEFAULT "08:00"
            )',
            'CREATE TABLE notificaciones (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL,
                tipo_evento TEXT, estado TEXT, created_at TEXT, updated_at TEXT NULL
            )',
            'CREATE TABLE notificacion_entregas (
                id INTEGER PRIMARY KEY, notificacion_id INTEGER, canal TEXT, estado TEXT,
                enviada_en TEXT NULL, updated_at TEXT NULL
            )',
            'CREATE TABLE notificacion_whatsapp_entregas (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER NULL, empleado_id INTEGER NULL,
                usuario_id INTEGER NULL, tipo_evento TEXT, clave_entrega TEXT, external_ref TEXT,
                telefono TEXT NULL, instance_id TEXT NULL, mensaje TEXT, estado TEXT, intentos INTEGER DEFAULT 0,
                proximo_intento TEXT NULL, enviada_en TEXT NULL, ultimo_error TEXT NULL,
                gateway_message_id TEXT NULL, gateway_status TEXT NULL,
                created_at TEXT, updated_at TEXT NULL
            )',
            'CREATE TABLE notificacion_empresa_entregas (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, tipo_evento TEXT, estado TEXT,
                enviada_en TEXT NULL, updated_at TEXT NULL, created_at TEXT
            )',
            'CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER)',
            'CREATE TABLE integraciones_telemetria (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, activo INTEGER,
                ultimo_ok_en TEXT NULL, consecutivos_fallidos INTEGER DEFAULT 0
            )',
        ];
        foreach ($statements as $sql) {
            $this->database->query($sql);
        }
    }
}
