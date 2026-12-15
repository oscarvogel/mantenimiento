<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Measurement\CorrectReadingCommand;
use App\Application\Measurement\CorrectReadingHandler;
use App\Application\PreventiveMaintenance\MaterializarAvisoVencido;
use App\Application\PreventiveMaintenance\ReevaluateEquipmentAfterReading;
use App\Domain\PreventiveMaintenance\AvisoPlan;
use App\Domain\PreventiveMaintenance\EvaluadorVencimiento;
use App\Domain\PreventiveMaintenance\PlanMantenimiento;
use App\Infrastructure\Assets\CodeIgniterEquipmentRepository;
use App\Infrastructure\Measurement\CodeIgniterReadingCorrectionRepository;
use App\Infrastructure\Measurement\CodeIgniterReadingRepository;
use App\Infrastructure\Measurement\CodeIgniterUnitOfWork;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterMaintenanceNoticeRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPlanMantenimientoRepository;
use App\Infrastructure\PreventiveMaintenance\CodeIgniterPreventiveAssetGateway;
use App\Infrastructure\PreventiveMaintenance\SystemClock;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CorrectReadingReevaluationSqliteTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de integración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->database->query(
            'CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre TEXT, controla_km INTEGER, controla_horas INTEGER, activo INTEGER DEFAULT 1)'
        );
        $this->database->query(
            'CREATE TABLE marcas (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)'
        );
        $this->database->query(
            'CREATE TABLE modelos (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)'
        );
        $this->database->query(
            'CREATE TABLE equipos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER, '
            . 'codigo TEXT, patente TEXT NULL, marca_id INTEGER NULL, modelo_id INTEGER NULL, anio INTEGER NULL, '
            . 'chasis TEXT NULL, motor TEXT NULL, capacidad_tanque_litros INTEGER NULL, km_actual BIGINT NULL, '
            . 'horas_actuales TEXT NULL, estado TEXT, fecha_alta TEXT NULL, fecha_baja TEXT NULL, observaciones TEXT NULL, '
            . 'deleted_at TEXT NULL, updated_at TEXT NULL, updated_by INTEGER NULL)'
        );
        $this->database->query(
            'CREATE TABLE lecturas_equipo ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER, '
            . 'fecha_lectura TEXT, kilometraje BIGINT NULL, horometro TEXT NULL, origen TEXT, referencia_origen TEXT NULL, '
            . 'usuario_id INTEGER NULL, motivo_correccion TEXT NULL, lectura_corregida_id INTEGER NULL, '
            . 'observaciones TEXT NULL, anulada INTEGER DEFAULT 0, anulada_at TEXT NULL, anulada_por INTEGER NULL, '
            . 'motivo_anulacion TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        $this->database->query(
            'CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT NOT NULL)'
        );
        $this->database->query(
            'CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, activo INTEGER DEFAULT 1, '
            . 'intervalo_km BIGINT NULL, intervalo_horas TEXT NULL, intervalo_dias INTEGER NULL, '
            . 'anticipacion_km BIGINT NULL, anticipacion_horas TEXT NULL, anticipacion_dias INTEGER NULL, prioridad TEXT NULL)'
        );
        $this->database->query(
            'CREATE TABLE planes_mantenimiento ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER, tipo_servicio_id INTEGER, '
            . 'origen_plantilla_id INTEGER NULL, origen_plantilla_item_id INTEGER NULL, '
            . 'intervalo_km BIGINT NULL, intervalo_horas TEXT NULL, intervalo_dias INTEGER NULL, '
            . 'anticipacion_km BIGINT NULL, anticipacion_horas TEXT NULL, anticipacion_dias INTEGER NULL, '
            . 'base_km BIGINT NULL, base_horas TEXT NULL, base_fecha TEXT NULL, '
            . 'proximo_km BIGINT NULL, proximas_horas TEXT NULL, proxima_fecha TEXT NULL, '
            . 'prioridad TEXT, activo INTEGER DEFAULT 1, clave_activa INTEGER NULL, observaciones TEXT NULL, '
            . 'created_by INTEGER NULL, updated_by INTEGER NULL, created_at TEXT NULL, updated_at TEXT NULL, deleted_at TEXT NULL)'
        );
        $this->database->query(
            'CREATE TABLE avisos_plan ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, plan_id INTEGER, equipo_id INTEGER, '
            . 'clave_ciclo TEXT, estado_calculado TEXT, criterios_disparadores TEXT, detalle_evaluacion TEXT NULL, '
            . 'fecha_deteccion TEXT, estado_gestion TEXT, fecha_resolucion TEXT NULL, motivo_resolucion TEXT NULL, '
            . 'created_by INTEGER NULL, created_at TEXT NULL, updated_at TEXT NULL)'
        );
        $this->database->query(
            'CREATE TABLE ordenes_trabajo ('
            . 'id INTEGER PRIMARY KEY, numero TEXT, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER, '
            . 'plan_id INTEGER NULL, estado TEXT, fecha_finalizacion TEXT NULL, km_salida BIGINT NULL, '
            . 'horas_salida TEXT NULL, trabajo_realizado TEXT NULL, updated_at TEXT NULL, updated_by INTEGER NULL)'
        );
        $this->database->query(
            'CREATE TABLE orden_estado_historial ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, orden_id INTEGER, estado_anterior TEXT, '
            . 'estado_nuevo TEXT, fecha TEXT, usuario_id INTEGER, comentario TEXT, created_at TEXT NULL)'
        );

        $this->database->table('tipos_equipo')->insert([
            'id' => 3, 'nombre' => 'Camión', 'controla_km' => 1, 'controla_horas' => 1, 'activo' => 1,
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 4, 'empresa_id' => 5, 'nombre' => 'Operador'],
            ['id' => 9, 'empresa_id' => 5, 'nombre' => 'Responsable'],
        ]);
        $this->database->table('equipos')->insert([
            'id' => 10, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 3,
            'codigo' => 'CAM-01', 'estado' => 'ACTIVO', 'fecha_alta' => '2026-01-01',
            'km_actual' => 99_999, 'horas_actuales' => null, 'deleted_at' => null,
        ]);
        $this->database->table('tipos_servicio')->insert([
            'id' => 3, 'empresa_id' => 5, 'activo' => 1,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'prioridad' => 'MEDIA',
        ]);
        $this->database->table('planes_mantenimiento')->insert([
            'id' => 12, 'empresa_id' => 5, 'equipo_id' => 10, 'tipo_servicio_id' => 3,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'base_km' => 90_000, 'base_horas' => null, 'base_fecha' => null,
            'proximo_km' => 100_000, 'proximas_horas' => null, 'proxima_fecha' => null,
            'prioridad' => 'MEDIA', 'activo' => 1, 'clave_activa' => 1, 'created_by' => 9, 'deleted_at' => null,
        ]);
        $this->database->table('lecturas_equipo')->insert([
            'id' => 81, 'empresa_id' => 5, 'sucursal_id' => 9, 'equipo_id' => 10,
            'fecha_lectura' => '2026-12-01 08:00:00', 'kilometraje' => 99_999, 'horometro' => null,
            'origen' => 'MANUAL', 'referencia_origen' => null, 'usuario_id' => 4,
            'observaciones' => null, 'motivo_correccion' => null, 'lectura_corregida_id' => null,
            'anulada' => 0, 'anulada_at' => null, 'anulada_por' => null, 'motivo_anulacion' => null,
        ]);
        $this->database->table('ordenes_trabajo')->insert([
            'id' => 44, 'numero' => 'OT-2026-000044', 'empresa_id' => 5, 'sucursal_id' => 9,
            'equipo_id' => 10, 'plan_id' => 12, 'estado' => 'FINALIZADA',
            'fecha_finalizacion' => '2026-11-30 12:00:00', 'km_salida' => 99_999,
            'horas_salida' => null, 'trabajo_realizado' => 'Service',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCorrectionReevaluatesPlanAndCreatesOverdueNotice(): void
    {
        $result = $this->handler()->execute(
            $this->actor(),
            new CorrectReadingCommand(10, 81, 105_000, null, 'Error de carga', new DateTimeImmutable('2026-12-15 10:00:00')),
        );

        $equipment = $this->database->table('equipos')->where('id', 10)->get()->getRowArray();
        $original = $this->database->table('lecturas_equipo')->where('id', 81)->get()->getRowArray();
        $notices = $this->database->table('avisos_plan')->get()->getResultArray();

        self::assertSame(105_000, $result->currentKilometers);
        self::assertSame(105_000, (int) $equipment['km_actual']);
        self::assertSame(1, (int) $original['anulada']);
        self::assertSame(2, $this->database->table('lecturas_equipo')->countAllResults());
        self::assertCount(1, $notices);
        self::assertSame('PENDIENTE', $notices[0]['estado_gestion']);
        self::assertSame('KILOMETRAJE', $notices[0]['criterios_disparadores']);
    }

    public function testCorrectionLeavesPlanUpToDateAndResolvesCurrentCycleNotice(): void
    {
        $plan = PlanMantenimiento::reconstituir(
            12, 5, 10, 3,
            10_000, null, null,
            1_000, null, null,
            90_000, null, null,
            100_000, null, null,
            'MEDIA', true, null,
        );
        $this->database->table('avisos_plan')->insert([
            'empresa_id' => 5,
            'plan_id' => 12,
            'equipo_id' => 10,
            'clave_ciclo' => AvisoPlan::claveCicloPara($plan),
            'estado_calculado' => 'VENCIDO',
            'criterios_disparadores' => 'KILOMETRAJE',
            'fecha_deteccion' => '2026-12-01 08:00:00',
            'estado_gestion' => 'PENDIENTE',
        ]);

        $this->handler()->execute(
            $this->actor(),
            new CorrectReadingCommand(10, 81, 95_000, null, 'Error de carga', new DateTimeImmutable('2026-12-15 10:00:00')),
        );

        $equipment = $this->database->table('equipos')->where('id', 10)->get()->getRowArray();
        $notice = $this->database->table('avisos_plan')->get()->getRowArray();
        self::assertSame(95_000, (int) $equipment['km_actual']);
        self::assertSame('RESUELTO', $notice['estado_gestion']);
        self::assertNotNull($notice['fecha_resolucion']);
        self::assertStringContainsString('Lectura corregida', (string) $notice['motivo_resolucion']);
        self::assertStringContainsString('100.000', (string) $notice['motivo_resolucion']);
    }

    public function testFailureDuringReevaluationRollsBackReadingAnnulmentEquipmentWorkOrderAndNotice(): void
    {
        $this->database->query(
            "CREATE TRIGGER fail_notice BEFORE INSERT ON avisos_plan "
            . "BEGIN SELECT RAISE(ABORT, 'fallo simulado de aviso'); END"
        );
        $this->database->table('planes_mantenimiento')->where('id', 12)->update([
            'base_km' => 120_000,
            'proximo_km' => 130_000,
        ]);
        $this->database->table('lecturas_equipo')->where('id', 81)->update([
            'origen' => 'ORDEN_TRABAJO',
            'referencia_origen' => 'OT#44',
        ]);

        try {
            $this->handler()->execute(
                $this->actor(),
                new CorrectReadingCommand(10, 81, 135_000, null, 'Error de carga', new DateTimeImmutable('2026-12-15 10:00:00')),
            );
            self::fail('La materialización del aviso debió fallar.');
        } catch (Throwable) {
            // Esperado: la transacción completa debe revertirse.
        }

        $equipment = $this->database->table('equipos')->where('id', 10)->get()->getRowArray();
        $original = $this->database->table('lecturas_equipo')->where('id', 81)->get()->getRowArray();
        $order = $this->database->table('ordenes_trabajo')->where('id', 44)->get()->getRowArray();
        $plan = $this->database->table('planes_mantenimiento')->where('id', 12)->get()->getRowArray();

        self::assertSame(99_999, (int) $equipment['km_actual']);
        self::assertSame(0, (int) $original['anulada']);
        self::assertSame(1, $this->database->table('lecturas_equipo')->countAllResults());
        self::assertSame(99_999, (int) $order['km_salida']);
        self::assertSame(0, $this->database->table('orden_estado_historial')->countAllResults());
        self::assertSame(0, $this->database->table('avisos_plan')->countAllResults());
        self::assertSame(120_000, (int) $plan['base_km']);
    }

    private function handler(): CorrectReadingHandler
    {
        $database = $this->database;
        $notices = new CodeIgniterMaintenanceNoticeRepository($database);

        return new CorrectReadingHandler(
            new CodeIgniterEquipmentRepository($database),
            new CodeIgniterReadingRepository($database),
            new CodeIgniterReadingCorrectionRepository($database),
            new CodeIgniterUnitOfWork($database),
            null,
            null,
            new ReevaluateEquipmentAfterReading(
                new CodeIgniterPlanMantenimientoRepository($database),
                new CodeIgniterPreventiveAssetGateway($database),
                new SystemClock(),
                new EvaluadorVencimiento(),
                new MaterializarAvisoVencido($notices),
                $notices,
            ),
        );
    }

    private function actor(): ActorContext
    {
        return new ActorContext(9, 5, false, false, ['Responsable'], ['lecturas.corregir'], [9]);
    }
}
