<?php

declare(strict_types=1);

use App\Application\Expirations\SubmitExpirationProposal;
use App\Infrastructure\Expirations\CodeIgniterDriverExpirationDigestReader;
use App\Infrastructure\Expirations\CodeIgniterExpirationPublicLinkRepository;
use App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository;
use App\Infrastructure\Expirations\CodeIgniterExpirationUnitOfWork;
use App\Infrastructure\Notifications\CodeIgniterDriverNotificationEligibilityReader;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class SubmitExpirationProposalTest extends TestCase
{
    private BaseConnection $db;

    private CodeIgniterExpirationPublicLinkRepository $links;

    private SubmitExpirationProposal $useCase;

    private string $plainToken;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la propuesta pública requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seed();

        $this->links = new CodeIgniterExpirationPublicLinkRepository(
            $this->db,
            static fn (string $plain): ?string => base64_encode($plain),
            static fn (?string $stored): ?string => $stored === null ? null : base64_decode($stored),
        );
        $this->plainToken = $this->links->issueOrReuse(
            5,
            55,
            'resumen_vencimientos:empresa:5:chofer:55:fecha:20261127',
            new DateTimeImmutable('2026-11-30 10:00:00'),
            '2026-11-27 10:00:00',
        );

        $this->useCase = new SubmitExpirationProposal(
            new CodeIgniterExpirationRegularizationRepository($this->db),
            $this->links,
            new CodeIgniterDriverExpirationDigestReader($this->db, new CodeIgniterDriverNotificationEligibilityReader($this->db)),
            new CodeIgniterExpirationUnitOfWork($this->db),
        );
    }

    public function testValidSubmissionCreatesOnePendingWithAttachmentAndConsumesLink(): void
    {
        $id = $this->executeSubmission($this->freshLink($this->plainToken));

        $regularization = $this->db->table('vencimiento_regularizaciones')->where('id', $id)->get()->getRowArray();
        self::assertNotNull($regularization);
        self::assertSame('PENDIENTE', $regularization['estado']);
        self::assertSame(55, (int) $regularization['empleado_id']);
        self::assertSame('2027-12-02', $regularization['nueva_fecha_vencimiento']);
        self::assertSame('2026-12-02', $regularization['fecha_emision']);
        self::assertSame('RTO-123', $regularization['numero_documento']);

        $extraction = json_decode((string) $regularization['datos_extraccion'], true);
        self::assertIsArray($extraction);
        self::assertNotEmpty($extraction['advertencias'] ?? null);
        self::assertStringContainsString('ZZZ999', implode(' ', $extraction['advertencias']));
        self::assertSame('2026-11-27', $extraction['vencimiento_vigente_al_enviar']);

        $attachment = $this->db->table('vencimiento_regularizacion_adjuntos')
            ->where('regularizacion_id', $id)->get()->getRowArray();
        self::assertNotNull($attachment);
        self::assertSame('5/abc123.pdf', $attachment['ruta_archivo']);

        $used = $this->links->resolveByHash(hash('sha256', $this->plainToken));
        self::assertNotNull($used['usado_at']);
    }

    public function testResubmissionWithConsumedLinkDoesNotDuplicate(): void
    {
        $this->executeSubmission($this->freshLink($this->plainToken));

        try {
            $this->executeSubmission($this->freshLink($this->plainToken));
            self::fail('El segundo envío con el enlace usado debía rechazarse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('ya fue usado', $exception->getMessage());
        }

        self::assertSame(1, $this->db->table('vencimiento_regularizaciones')->countAllResults());
        self::assertSame(1, $this->db->table('vencimiento_regularizacion_adjuntos')->countAllResults());
    }

    public function testDuplicatePendingFromAnotherLinkDoesNotDuplicateOrConsumeIt(): void
    {
        $this->executeSubmission($this->freshLink($this->plainToken));

        $otherPlain = $this->links->issueOrReuse(
            5,
            55,
            'resumen_vencimientos:empresa:5:chofer:55:fecha:20261128',
            new DateTimeImmutable('2026-12-01 10:00:00'),
            '2026-11-28 10:00:00',
        );

        try {
            $this->executeSubmission($this->freshLink($otherPlain), new DateTimeImmutable('2026-11-28 10:00:00'));
            self::fail('El segundo envío debía rechazarse: el vencimiento ya tiene una propuesta en curso.');
        } catch (DomainException $exception) {
            // El lector compartido ya excluye los vencimientos con propuesta
            // PENDIENTE, así que el mensaje es claro antes de tocar la BD.
            self::assertStringContainsString('ya no está entre los que te avisaron', $exception->getMessage());
        }

        self::assertSame(1, $this->db->table('vencimiento_regularizaciones')->countAllResults());
        self::assertSame(1, $this->db->table('vencimiento_regularizacion_adjuntos')->countAllResults());
        $otherLink = $this->links->resolveByHash(hash('sha256', $otherPlain));
        self::assertNull($otherLink['usado_at']);
    }

    public function testRepositoryGuardRejectsASecondPendingForTheSameExpiration(): void
    {
        $repository = new CodeIgniterExpirationRegularizationRepository($this->db);
        $regularization = new \App\Domain\Expirations\ExpirationRegularization(
            5,
            1,
            55,
            new DateTimeImmutable('2026-11-27'),
            new DateTimeImmutable('2027-12-02'),
        );
        $repository->createPending($regularization);

        try {
            $repository->createPending($regularization);
            self::fail('El guard de duplicado del repositorio debía rechazar la segunda PENDIENTE.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('regularización pendiente', $exception->getMessage());
        }

        self::assertSame(1, $this->db->table('vencimiento_regularizaciones')->countAllResults());
    }

    public function testExpiredLinkIsRejected(): void
    {
        $this->db->table('vencimiento_enlaces_publicos')
            ->where('token_hash', hash('sha256', $this->plainToken))
            ->update(['expira_at' => '2026-11-27 09:00:00']);

        try {
            $this->executeSubmission($this->freshLink($this->plainToken));
            self::fail('Un enlace vencido debía rechazarse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('venció', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('vencimiento_regularizaciones')->countAllResults());
    }

    /** @param array<string,mixed> $link */
    private function executeSubmission(array $link, ?DateTimeImmutable $now = null): int
    {
        return $this->useCase->execute(
            $link,
            1,
            new DateTimeImmutable('2027-12-02'),
            new DateTimeImmutable('2026-12-02'),
            'RTO-123',
            [
                'metodo_carga' => 'IA',
                'patente_leida' => 'ZZZ999',
                'tipo_documento_texto' => 'RTO',
                'fecha_emision_leida' => '2026-12-02',
                'fecha_vencimiento_leida' => '2027-12-02',
                'plazo_condicional_leido' => '2027-01-02',
                'confianzas' => ['patente' => 0.97],
            ],
            ['path' => '5/abc123.pdf', 'name' => 'comprobante.pdf', 'mime' => 'application/pdf', 'bytes' => 4321],
            $now ?? new DateTimeImmutable('2026-11-27 10:00:00'),
        );
    }

    /** @return array<string,mixed> */
    private function freshLink(string $plain): array
    {
        $link = $this->links->resolveByHash(hash('sha256', $plain));
        self::assertNotNull($link);

        return $link;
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
            CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER,
                tipo_equipo_id INTEGER, codigo TEXT, patente TEXT NULL, estado TEXT, deleted_at TEXT NULL);
            CREATE TABLE employee_equipment_assignments (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                empleado_id INTEGER, equipo_id INTEGER, rol TEXT, fecha_desde TEXT, fecha_hasta TEXT NULL);
            CREATE TABLE tipos_vencimiento (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                dias_aviso_previo INTEGER, requiere_documento INTEGER, deleted_at TEXT NULL);
            CREATE TABLE vencimientos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER NULL,
                tipo_vencimiento_id INTEGER, sujeto_tipo TEXT, equipo_id INTEGER NULL, empleado_id INTEGER NULL,
                fecha_emision TEXT NULL, fecha_vencimiento TEXT, numero_documento TEXT NULL,
                observaciones TEXT NULL, origen TEXT, importacion_id INTEGER NULL, activo INTEGER,
                created_by INTEGER NULL, updated_by INTEGER NULL, created_at TEXT NULL, updated_at TEXT NULL,
                deleted_at TEXT NULL);
            CREATE TABLE vencimiento_regularizaciones (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                vencimiento_id INTEGER, empleado_id INTEGER NULL, fecha_regularizacion TEXT,
                nueva_fecha_vencimiento TEXT, observaciones TEXT NULL, estado TEXT,
                revisado_por INTEGER NULL, revisado_at TEXT NULL, motivo_rechazo TEXT NULL,
                created_at TEXT, updated_at TEXT, fecha_emision TEXT NULL, numero_documento TEXT NULL,
                datos_extraccion TEXT NULL);
            CREATE TABLE vencimiento_regularizacion_adjuntos (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                regularizacion_id INTEGER, ruta_archivo TEXT, nombre_original TEXT, mime_type TEXT,
                tamano_bytes INTEGER, created_at TEXT);
            CREATE TABLE vencimiento_enlaces_publicos (id INTEGER PRIMARY KEY, empresa_id INTEGER,
                empleado_id INTEGER, clave_entrega TEXT, token_hash TEXT, token_cifrado TEXT NULL,
                expira_at TEXT, revocado_at TEXT NULL, usado_at TEXT NULL, created_at TEXT NULL,
                updated_at TEXT NULL);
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
            'id' => 10, 'empresa_id' => 5, 'sucursal_id' => 3, 'tipo_equipo_id' => 1,
            'codigo' => 'CAM-01', 'patente' => 'HWW968', 'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->db->table('employee_equipment_assignments')->insert([
            'id' => 1, 'empresa_id' => 5, 'empleado_id' => 55, 'equipo_id' => 10,
            'rol' => 'CHOFER', 'fecha_desde' => '2026-01-01', 'fecha_hasta' => null,
        ]);
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 5, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30,
            'requiere_documento' => 0, 'deleted_at' => null,
        ]);
        $this->db->table('vencimientos')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 3, 'tipo_vencimiento_id' => 1,
            'sujeto_tipo' => 'EQUIPO', 'equipo_id' => 10, 'empleado_id' => null,
            'fecha_emision' => '2025-11-27', 'fecha_vencimiento' => '2026-11-27',
            'numero_documento' => 'OLD-1', 'observaciones' => null, 'origen' => 'MANUAL',
            'importacion_id' => null, 'activo' => 1, 'created_by' => 7, 'updated_by' => 7,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'deleted_at' => null,
        ]);
    }
}
