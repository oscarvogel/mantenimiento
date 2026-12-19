<?php

declare(strict_types=1);

use App\Application\Notifications\ExpirationProposalNoticeMessageBuilder;
use App\Application\Notifications\NotifyResponsiblesOfExpirationProposal;
use App\Application\Notifications\Port\GlobalNotificationSettingsStore;
use App\Application\Notifications\Port\NotificationClock;
use App\Application\Notifications\Port\WhatsAppNotificationGateway;
use App\Domain\Notifications\DriverNotificationTypes;
use App\Domain\Notifications\WhatsAppPhone;
use App\Infrastructure\Notifications\CodeIgniterDriverNotificationEligibilityReader;
use App\Infrastructure\Notifications\CodeIgniterExpirationProposalNoticeContextReader;
use App\Infrastructure\Notifications\CodeIgniterWhatsAppNotificationDeliveryQueue;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Addendum 19/12/2026: al crearse la regularización PENDIENTE desde la
 * página pública, cada responsable de mantenimiento con teléfono válido
 * recibe exactamente un WhatsApp encolado con el enlace al panel.
 */
final class WhatsAppExpirationProposalResponsibleNoticeTest extends TestCase
{
    private BaseConnection $db;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del aviso al responsable requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seed();
    }

    public function testNotifiesEachResponsibleWithValidPhoneExactlyOnce(): void
    {
        $queued = $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos');

        self::assertSame(2, $queued);
        $rows = $this->deliveries();
        self::assertCount(2, $rows);

        // Sólo María y Segundo: rol responsable, activos, de la empresa y
        // con teléfono normalizable. Quedan fuera el sin teléfono, el
        // técnico, el inactivo y el responsable de otra empresa.
        $userIds = array_map(static fn (array $row): int => (int) $row['usuario_id'], $rows);
        sort($userIds);
        self::assertSame([7, 12], $userIds);

        foreach ($rows as $row) {
            self::assertNull($row['empleado_id']);
            self::assertSame(10, (int) $row['equipo_id']);
            self::assertSame(5, (int) $row['empresa_id']);
            self::assertSame('usuario.vencimiento_propuesta_pendiente', $row['tipo_evento']);
            self::assertFalse(DriverNotificationTypes::targetsDriver((string) $row['tipo_evento']));
            self::assertSame('PENDIENTE', $row['estado']);
            self::assertStringContainsString('Juan Pérez', $row['mensaje']);
            self::assertStringContainsString('CAM-01', $row['mensaje']);
            self::assertStringContainsString('HWW968', $row['mensaje']);
            self::assertStringContainsString('VTV / ITV', $row['mensaje']);
            self::assertStringContainsString('27/11/2026', $row['mensaje']);
            self::assertStringContainsString('02/12/2027', $row['mensaje']);
            self::assertStringContainsString('https://example.test/mantenimiento/vencimientos', $row['mensaje']);
            self::assertStringContainsString('⚠️ Tiene advertencias de la IA: revisá la foto antes de aprobar', $row['mensaje']);
            self::assertStringNotContainsString('/publico/vencimientos/', $row['mensaje']);
        }

        $keys = array_map(static fn (array $row): string => (string) $row['clave_entrega'], $rows);
        sort($keys);
        self::assertSame([
            'vencimiento_propuesta_pendiente:empresa:5:regularizacion:77:usuario:12',
            'vencimiento_propuesta_pendiente:empresa:5:regularizacion:77:usuario:7',
        ], $keys);
    }

    public function testRetryingTheNoticeDoesNotDuplicateDeliveries(): void
    {
        self::assertSame(2, $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));
        self::assertSame(0, $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));

        self::assertCount(2, $this->deliveries());
    }

    public function testPilotModeSendsToPilotPhoneNamingRecipientAndDriver(): void
    {
        $notifier = $this->notifier(pilotEnabled: true);

        self::assertSame(2, $notifier->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));

        $rows = $this->deliveries();
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('5493514449999', $row['telefono']);
            self::assertStringContainsString('PRUEBA CONTROLADA', $row['mensaje']);
            self::assertStringContainsString('Juan Pérez', $row['mensaje']);
        }
        $messages = implode("\n", array_column($rows, 'mensaje'));
        self::assertStringContainsString('María Responsable', $messages);
        self::assertStringContainsString('Segundo Responsable', $messages);
        // El enlace sigue siendo al panel real, no al piloto.
        self::assertStringContainsString('https://example.test/mantenimiento/vencimientos', $messages);
    }

    public function testCompanyWithoutWhatsAppEnabledQueuesNothing(): void
    {
        $this->db->table('empresas')->where('id', 5)->update(['notificaciones_whatsapp_habilitadas' => 0]);

        self::assertSame(0, $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));
        self::assertCount(0, $this->deliveries());
    }

    public function testUnavailableGatewayQueuesNothing(): void
    {
        self::assertSame(0, $this->notifier(gatewayAvailable: false)->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));
        self::assertCount(0, $this->deliveries());
    }

    public function testNoResponsibleWithValidPhoneQueuesNothing(): void
    {
        $this->db->table('usuarios')->whereIn('id', [7, 12])->update(['telefono' => '123']);

        self::assertSame(0, $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));
        self::assertCount(0, $this->deliveries());
    }

    public function testMessageOmitsWarningLineWhenExtractionHasNoWarnings(): void
    {
        $this->db->table('vencimiento_regularizaciones')->where('id', 77)->update([
            'datos_extraccion' => json_encode([
                'metodo_carga' => 'IA',
                'vencimiento_vigente_al_enviar' => '2026-11-27',
                'advertencias' => [],
            ]),
        ]);

        self::assertSame(2, $this->notifier()->notifyResponsiblesOfProposal(77, 'https://example.test/mantenimiento/vencimientos'));

        foreach ($this->deliveries() as $row) {
            self::assertStringNotContainsString('Tiene advertencias de la IA', $row['mensaje']);
            self::assertStringContainsString('27/11/2026', $row['mensaje']);
        }
    }

    public function testPublicControllerNotifiesAfterExecutingTheProposalAndSwallowsFailures(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Controllers/PublicExpirationDocuments.php');

        $executeAt = strpos($source, '$regularizationId = $useCase->execute(');
        $notifyAt = strpos($source, '$this->notifyResponsiblesOfExpirationProposal($regularizationId)');
        self::assertNotFalse($executeAt);
        self::assertNotFalse($notifyAt);
        self::assertGreaterThan($executeAt, $notifyAt);
        self::assertStringContainsString('No se pudo avisar a los responsables por la propuesta de vencimiento', $source);
        self::assertStringContainsString("base_url('mantenimiento/vencimientos')", $source);
    }

    private function notifier(bool $pilotEnabled = false, bool $gatewayAvailable = true): NotifyResponsiblesOfExpirationProposal
    {
        $gateway = new ExpirationProposalNoticeGateway($gatewayAvailable);
        $settings = new ExpirationProposalNoticeSettings($pilotEnabled);
        $clock = new ExpirationProposalNoticeClock();
        $queue = new CodeIgniterWhatsAppNotificationDeliveryQueue(
            $clock,
            $gateway,
            $settings,
            $this->db,
            new CodeIgniterDriverNotificationEligibilityReader($this->db),
        );

        return new NotifyResponsiblesOfExpirationProposal(
            new CodeIgniterExpirationProposalNoticeContextReader($this->db),
            $queue,
            $gateway,
            $settings,
            $clock,
            new ExpirationProposalNoticeMessageBuilder(),
        );
    }

    /** @return list<array<string,mixed>> */
    private function deliveries(): array
    {
        return $this->db->table('notificacion_whatsapp_entregas')->orderBy('usuario_id', 'ASC')->get()->getResultArray();
    }

    private function createSchema(): void
    {
        // Tipos alineados con las migraciones reales donde una divergencia
        // daría verde falso: equipos.estado es VARCHAR ('ACTIVO'), las
        // fechas son DATE/TEXT y clave_entrega es única.
        $statements = <<<'SQL'
            CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT, nombre_fantasia TEXT,
                estado INTEGER, deleted_at TEXT NULL, notificaciones_whatsapp_habilitadas INTEGER,
                whatsapp_instance_id TEXT NULL);
            CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                apellido TEXT, telefono TEXT NULL, activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT,
                patente TEXT NULL, estado TEXT, deleted_at TEXT NULL);
            CREATE TABLE tipos_vencimiento (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                dias_aviso_previo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE vencimientos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL,
                equipo_id INTEGER NULL, empleado_id INTEGER NULL, tipo_vencimiento_id INTEGER,
                sujeto_tipo TEXT, fecha_vencimiento TEXT, activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE vencimiento_regularizaciones (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                vencimiento_id INTEGER, empleado_id INTEGER NULL, fecha_regularizacion TEXT,
                nueva_fecha_vencimiento TEXT, observaciones TEXT NULL, estado TEXT,
                revisado_por INTEGER NULL, revisado_at TEXT NULL, motivo_rechazo TEXT NULL,
                created_at TEXT, updated_at TEXT, fecha_emision TEXT NULL, numero_documento TEXT NULL,
                datos_extraccion TEXT NULL);
            CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                telefono TEXT NULL, activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT);
            CREATE TABLE usuario_roles (id INTEGER PRIMARY KEY, usuario_id INTEGER, rol_id INTEGER,
                created_at TEXT NULL);
            CREATE TABLE notificacion_whatsapp_entregas (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                equipo_id INTEGER NULL, empleado_id INTEGER NULL, usuario_id INTEGER NULL,
                tipo_evento TEXT, clave_entrega TEXT UNIQUE, external_ref TEXT, telefono TEXT NULL,
                instance_id TEXT NULL, mensaje TEXT, estado TEXT, gateway_message_id TEXT NULL,
                gateway_status TEXT NULL, provider_message_id TEXT NULL, intentos INTEGER DEFAULT 0,
                proximo_intento TEXT NULL, enviada_en TEXT NULL, ultimo_error TEXT NULL,
                motivo_cancelacion TEXT NULL, created_at TEXT, updated_at TEXT);
            SQL;

        foreach (array_filter(array_map('trim', explode(';', $statements))) as $statement) {
            $this->db->query($statement);
        }
    }

    private function seed(): void
    {
        $this->db->table('empresas')->insertBatch([
            ['id' => 5, 'razon_social' => 'Transportes SA', 'nombre_fantasia' => 'TSA', 'estado' => 1,
                'deleted_at' => null, 'notificaciones_whatsapp_habilitadas' => 1, 'whatsapp_instance_id' => 'inst-5'],
            ['id' => 6, 'razon_social' => 'Otra SA', 'nombre_fantasia' => 'Otra', 'estado' => 1,
                'deleted_at' => null, 'notificaciones_whatsapp_habilitadas' => 1, 'whatsapp_instance_id' => 'inst-6'],
        ]);
        $this->db->table('empleados')->insert([
            'id' => 55, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez',
            'telefono' => '5493514449999', 'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 5, 'codigo' => 'CAM-01', 'patente' => 'HWW968',
            'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 5, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30, 'deleted_at' => null,
        ]);
        $this->db->table('vencimientos')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 3, 'equipo_id' => 10, 'empleado_id' => null,
            'tipo_vencimiento_id' => 1, 'sujeto_tipo' => 'EQUIPO', 'fecha_vencimiento' => '2026-11-27',
            'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('vencimiento_regularizaciones')->insert([
            'id' => 77, 'empresa_id' => 5, 'vencimiento_id' => 1, 'empleado_id' => 55,
            'fecha_regularizacion' => '2026-11-27', 'nueva_fecha_vencimiento' => '2027-12-02',
            'observaciones' => null, 'estado' => 'PENDIENTE', 'revisado_por' => null,
            'revisado_at' => null, 'motivo_rechazo' => null,
            'created_at' => '2026-11-27 10:00:00', 'updated_at' => '2026-11-27 10:00:00',
            'fecha_emision' => '2026-12-02', 'numero_documento' => 'RTO-123',
            'datos_extraccion' => json_encode([
                'metodo_carga' => 'IA',
                'patente_leida' => 'ZZZ999',
                'vencimiento_vigente_al_enviar' => '2026-11-27',
                'advertencias' => ['La patente leída en la foto (ZZZ999) no coincide con la del equipo (HWW968).'],
            ]),
        ]);
        $this->db->table('roles')->insertBatch([
            ['id' => 2, 'nombre' => 'Responsable de mantenimiento'],
            ['id' => 3, 'nombre' => 'Tecnico u operador'],
        ]);
        $this->db->table('usuarios')->insertBatch([
            ['id' => 7, 'empresa_id' => 5, 'nombre' => 'María Responsable', 'telefono' => '5493514440001', 'activo' => 1, 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 5, 'nombre' => 'Segundo Responsable', 'telefono' => '5493514440002', 'activo' => 1, 'deleted_at' => null],
            ['id' => 8, 'empresa_id' => 5, 'nombre' => 'Pedro Sin Telefono', 'telefono' => null, 'activo' => 1, 'deleted_at' => null],
            ['id' => 9, 'empresa_id' => 5, 'nombre' => 'Lucía Tecnico', 'telefono' => '5493514440003', 'activo' => 1, 'deleted_at' => null],
            ['id' => 10, 'empresa_id' => 5, 'nombre' => 'Ana Inactiva', 'telefono' => '5493514440004', 'activo' => 0, 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 6, 'nombre' => 'Carlos Otra Empresa', 'telefono' => '5493514440005', 'activo' => 1, 'deleted_at' => null],
        ]);
        $this->db->table('usuario_roles')->insertBatch([
            ['id' => 1, 'usuario_id' => 7, 'rol_id' => 2],
            ['id' => 2, 'usuario_id' => 12, 'rol_id' => 2],
            ['id' => 3, 'usuario_id' => 8, 'rol_id' => 2],
            ['id' => 4, 'usuario_id' => 9, 'rol_id' => 3],
            ['id' => 5, 'usuario_id' => 10, 'rol_id' => 2],
            ['id' => 6, 'usuario_id' => 11, 'rol_id' => 2],
        ]);
    }
}

final class ExpirationProposalNoticeClock implements NotificationClock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-27 10:00:00');
    }
}

final class ExpirationProposalNoticeGateway implements WhatsAppNotificationGateway
{
    public function __construct(private readonly bool $available = true)
    {
    }

    public function sendText(string $phone, string $message, string $externalRef, ?string $actorId = null, ?string $actorName = null, ?string $instanceId = null): array
    {
        return ['messageId' => 'msg-1', 'status' => 'accepted'];
    }

    public function getMessageStatus(string $messageId, ?string $instanceId = null): array
    {
        return ['status' => 'accepted', 'providerMessageId' => $messageId, 'error' => null];
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function normalizePhone(string $phone): ?string
    {
        return WhatsAppPhone::normalize($phone);
    }
}

final class ExpirationProposalNoticeSettings implements GlobalNotificationSettingsStore
{
    public function __construct(private readonly bool $pilotEnabled = false)
    {
    }

    public function get(): array
    {
        return [
            'whatsapp_pilot_enabled' => $this->pilotEnabled,
            'whatsapp_pilot_phone' => '5493514449999',
            'whatsapp_instance_id' => 'inst-global',
        ];
    }

    public function save(array $settings, int $actorId): void
    {
    }
}
