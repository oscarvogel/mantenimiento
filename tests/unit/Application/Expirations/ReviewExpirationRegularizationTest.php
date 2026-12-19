<?php

declare(strict_types=1);

use App\Application\Audit\AuditEntry;
use App\Application\Audit\Port\AuditTrail;
use App\Application\Expirations\ReviewExpirationRegularization;
use App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository;
use App\Infrastructure\Expirations\CodeIgniterExpirationUnitOfWork;
use App\Infrastructure\Expirations\CodeIgniterExpirationVersionWriter;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ReviewExpirationRegularizationTest extends TestCase
{
    private BaseConnection $db;

    private RecordingExpirationAuditTrail $audit;

    private ReviewExpirationRegularization $useCase;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de revisión de regularizaciones requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seed();
        $this->audit = new RecordingExpirationAuditTrail();
        $this->useCase = $this->makeUseCase();
    }

    public function testApproveAppliesNewActiveVersionAndAudits(): void
    {
        $result = $this->useCase->approve(5, 1, 7, new DateTimeImmutable('2026-11-28 09:00:00'));

        self::assertSame('APROBADA', $result['status']);
        $newId = $result['new_expiration_id'];
        self::assertNotNull($newId);

        $newVersion = $this->db->table('vencimientos')->where('id', $newId)->get()->getRowArray();
        self::assertSame('2027-06-01', $newVersion['fecha_vencimiento']);
        self::assertSame('2026-12-02', $newVersion['fecha_emision']);
        self::assertSame('N-123', $newVersion['numero_documento']);
        self::assertSame(1, (int) $newVersion['activo']);
        self::assertSame('REGULARIZACION', $newVersion['origen']);

        $oldVersion = $this->db->table('vencimientos')->where('id', 1)->get()->getRowArray();
        self::assertSame(0, (int) $oldVersion['activo']);

        $activeForGroup = $this->db->table('vencimientos')
            ->where('empresa_id', 5)->where('tipo_vencimiento_id', 1)->where('equipo_id', 10)
            ->where('activo', 1)->where('deleted_at', null)
            ->countAllResults();
        self::assertSame(1, $activeForGroup);

        $regularization = $this->db->table('vencimiento_regularizaciones')->where('id', 1)->get()->getRowArray();
        self::assertSame('APROBADA', $regularization['estado']);
        self::assertSame(7, (int) $regularization['revisado_por']);

        self::assertCount(1, $this->audit->entries);
        $entry = $this->audit->entries[0];
        self::assertSame('vencimiento.regularizacion_aprobada', $entry->action->value);
        self::assertSame('2026-11-27', $entry->before['fecha_vencimiento']);
        self::assertSame('2027-06-01', $entry->after['fecha_vencimiento']);
        self::assertSame('regularizacion:1', $entry->after['origen']);
        self::assertSame(7, $entry->actorUserId);
    }

    public function testSecondApproveIsIdempotentAndCreatesNoVersion(): void
    {
        $this->useCase->approve(5, 1, 7, new DateTimeImmutable('2026-11-28 09:00:00'));
        $countAfterFirst = $this->db->table('vencimientos')->countAllResults();

        $result = $this->useCase->approve(5, 1, 7, new DateTimeImmutable('2026-11-28 10:00:00'));

        self::assertSame('YA_REVISADA', $result['status']);
        self::assertNull($result['new_expiration_id']);
        self::assertSame($countAfterFirst, $this->db->table('vencimientos')->countAllResults());
        self::assertCount(1, $this->audit->entries);
    }

    public function testApproveSupersededByManualRenewalAbortsWithoutMarking(): void
    {
        // Renovación manual posterior a la propuesta: la versión referida
        // deja de ser la activa.
        $this->db->table('vencimientos')->where('id', 1)->update(['activo' => 0]);
        $this->db->table('vencimientos')->insert([
            'id' => 2, 'empresa_id' => 5, 'sucursal_id' => 3, 'tipo_vencimiento_id' => 1,
            'sujeto_tipo' => 'EQUIPO', 'equipo_id' => 10, 'empleado_id' => null,
            'fecha_emision' => '2026-11-20', 'fecha_vencimiento' => '2027-01-15',
            'numero_documento' => 'MANUAL-1', 'observaciones' => null, 'origen' => 'MANUAL',
            'importacion_id' => null, 'activo' => 1, 'created_by' => 7, 'updated_by' => 7,
            'created_at' => '2026-11-20 00:00:00', 'updated_at' => '2026-11-20 00:00:00', 'deleted_at' => null,
        ]);

        try {
            $this->useCase->approve(5, 1, 7, new DateTimeImmutable('2026-11-28 09:00:00'));
            self::fail('La aprobación superada debía abortar.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('superada', $exception->getMessage());
        }

        $regularization = $this->db->table('vencimiento_regularizaciones')->where('id', 1)->get()->getRowArray();
        self::assertSame('PENDIENTE', $regularization['estado']);
        self::assertSame(2, $this->db->table('vencimientos')->countAllResults());
        self::assertSame('2027-01-15', $this->db->table('vencimientos')->where('id', 2)->get()->getRowArray()['fecha_vencimiento']);
        self::assertCount(0, $this->audit->entries);
    }

    public function testApproveRollsBackWhenAuditFails(): void
    {
        $this->audit->failOnRecord = true;
        $useCase = $this->makeUseCase();

        try {
            $useCase->approve(5, 1, 7, new DateTimeImmutable('2026-11-28 09:00:00'));
            self::fail('Si la auditoría falla, la operación sensible debía revertir.');
        } catch (RuntimeException) {
            // Esperado: la auditoría es parte de la transacción.
        }

        $regularization = $this->db->table('vencimiento_regularizaciones')->where('id', 1)->get()->getRowArray();
        self::assertSame('PENDIENTE', $regularization['estado']);
        self::assertSame(1, $this->db->table('vencimientos')->countAllResults());
        self::assertSame(1, (int) $this->db->table('vencimientos')->where('id', 1)->get()->getRowArray()['activo']);
    }

    public function testRejectRequiresReasonAndReleasesExpiration(): void
    {
        try {
            $this->useCase->reject(5, 1, 7, '  ', new DateTimeImmutable('2026-11-28 09:00:00'));
            self::fail('El rechazo sin motivo debía rechazarse.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('motivo', $exception->getMessage());
        }

        $result = $this->useCase->reject(5, 1, 7, 'La foto está ilegible', new DateTimeImmutable('2026-11-28 09:00:00'));
        self::assertSame('RECHAZADA', $result['status']);

        $regularization = $this->db->table('vencimiento_regularizaciones')->where('id', 1)->get()->getRowArray();
        self::assertSame('RECHAZADA', $regularization['estado']);
        self::assertSame('La foto está ilegible', $regularization['motivo_rechazo']);
        self::assertCount(1, $this->audit->entries);
        self::assertSame('vencimiento.regularizacion_rechazada', $this->audit->entries[0]->action->value);

        $again = $this->useCase->reject(5, 1, 7, 'otro motivo', new DateTimeImmutable('2026-11-28 10:00:00'));
        self::assertSame('YA_REVISADA', $again['status']);
    }

    private function makeUseCase(): ReviewExpirationRegularization
    {
        return new ReviewExpirationRegularization(
            new CodeIgniterExpirationRegularizationRepository($this->db),
            new CodeIgniterExpirationVersionWriter($this->db),
            new CodeIgniterExpirationUnitOfWork($this->db),
            $this->audit,
        );
    }

    private function createSchema(): void
    {
        $statements = <<<'SQL'
            CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                apellido TEXT, telefono TEXT NULL, activo INTEGER, deleted_at TEXT NULL);
            CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER,
                tipo_equipo_id INTEGER, codigo TEXT, patente TEXT NULL, estado TEXT, deleted_at TEXT NULL);
            CREATE TABLE tipos_vencimiento (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT,
                dias_aviso_previo INTEGER, requiere_documento INTEGER, activo INTEGER, deleted_at TEXT NULL);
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
            SQL;

        foreach (array_filter(array_map('trim', explode(';', $statements))) as $statement) {
            $this->db->query($statement);
        }
    }

    private function seed(): void
    {
        $this->db->table('empleados')->insert([
            'id' => 55, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez',
            'telefono' => '5493514449999', 'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 5, 'sucursal_id' => 3, 'tipo_equipo_id' => 1,
            'codigo' => 'CAM-01', 'patente' => 'HWW968', 'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 5, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30,
            'requiere_documento' => 0, 'activo' => 1, 'deleted_at' => null,
        ]);
        $this->db->table('vencimientos')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 3, 'tipo_vencimiento_id' => 1,
            'sujeto_tipo' => 'EQUIPO', 'equipo_id' => 10, 'empleado_id' => null,
            'fecha_emision' => '2025-11-27', 'fecha_vencimiento' => '2026-11-27',
            'numero_documento' => 'OLD-1', 'observaciones' => null, 'origen' => 'MANUAL',
            'importacion_id' => null, 'activo' => 1, 'created_by' => 7, 'updated_by' => 7,
            'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'deleted_at' => null,
        ]);
        $this->db->table('vencimiento_regularizaciones')->insert([
            'id' => 1, 'empresa_id' => 5, 'vencimiento_id' => 1, 'empleado_id' => 55,
            'fecha_regularizacion' => '2026-11-27', 'nueva_fecha_vencimiento' => '2027-06-01',
            'observaciones' => null, 'estado' => 'PENDIENTE', 'revisado_por' => null,
            'revisado_at' => null, 'motivo_rechazo' => null,
            'created_at' => '2026-11-27 10:00:00', 'updated_at' => '2026-11-27 10:00:00',
            'fecha_emision' => '2026-12-02', 'numero_documento' => 'N-123',
            'datos_extraccion' => '{"advertencias":["revisar plazo"]}',
        ]);
    }
}

final class RecordingExpirationAuditTrail implements AuditTrail
{
    /** @var list<AuditEntry> */
    public array $entries = [];

    public bool $failOnRecord = false;

    public function record(AuditEntry $entry): void
    {
        if ($this->failOnRecord) {
            throw new RuntimeException('auditoría no disponible (fake)');
        }
        $this->entries[] = $entry;
    }
}
