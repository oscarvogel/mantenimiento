<?php

declare(strict_types=1);

use App\Domain\Measurement\EquipmentReading;
use App\Domain\Measurement\UsageMeasurement;
use App\Infrastructure\Measurement\CodeIgniterReadingCorrectionRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterReadingCorrectionPlanRecalculationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del adaptador requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->database->query(
            'CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, deleted_at TEXT NULL)'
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
            'CREATE TABLE avisos_plan (id INTEGER PRIMARY KEY, empresa_id INTEGER, plan_id INTEGER, equipo_id INTEGER, '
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

        $this->database->table('equipos')->insert([
            'id' => 20, 'empresa_id' => 5, 'sucursal_id' => 9, 'deleted_at' => null,
        ]);
        $this->database->table('usuarios')->insert([
            'id' => 9, 'empresa_id' => 5, 'nombre' => 'Responsable',
        ]);
        $this->database->table('tipos_servicio')->insert([
            'id' => 3, 'empresa_id' => 5, 'activo' => 1,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'prioridad' => 'MEDIA',
        ]);
        $this->database->table('planes_mantenimiento')->insert([
            'id' => 12, 'empresa_id' => 5, 'equipo_id' => 20, 'tipo_servicio_id' => 3,
            'intervalo_km' => 10_000, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => 1_000, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'base_km' => 100_000, 'base_horas' => null, 'base_fecha' => null,
            'proximo_km' => 110_000, 'proximas_horas' => null, 'proxima_fecha' => null,
            'prioridad' => 'MEDIA', 'activo' => 1, 'clave_activa' => 1, 'created_by' => 9, 'deleted_at' => null,
        ]);
        $this->database->table('ordenes_trabajo')->insert([
            'id' => 44, 'numero' => 'OT-2026-000044', 'empresa_id' => 5, 'sucursal_id' => 9,
            'equipo_id' => 20, 'plan_id' => 12, 'estado' => 'FINALIZADA',
            'fecha_finalizacion' => '2026-11-30 12:00:00', 'km_salida' => 100_000,
            'horas_salida' => null, 'trabajo_realizado' => 'Service',
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCorrectingFinalizedWorkOrderReadingRecalculatesPlanAndKeepsWorkOrderHistory(): void
    {
        $repository = new CodeIgniterReadingCorrectionRepository($this->database);

        $event = $repository->synchronizeFinalizedWorkOrder(
            $this->workOrderReading(100_000, null),
            UsageMeasurement::from(95_000, null),
            82,
            9,
            'Corrección de kilometraje',
            null,
            new DateTimeImmutable('2026-12-15 10:00:00'),
        );

        $order = $this->database->table('ordenes_trabajo')->where('id', 44)->get()->getRowArray();
        $plan = $this->database->table('planes_mantenimiento')->where('id', 12)->get()->getRowArray();
        self::assertNotNull($event);
        self::assertSame('orden.rectificada', $event->type());
        self::assertSame(95_000, (int) $order['km_salida']);
        self::assertSame(95_000, (int) $plan['base_km']);
        self::assertSame(105_000, (int) $plan['proximo_km']);
        self::assertSame(1, $this->database->table('orden_estado_historial')->where('orden_id', 44)->countAllResults());
    }

    public function testCorrectionDoesNotOverwritePlanWhenCurrentBaseIsFromLaterCycle(): void
    {
        $this->database->table('planes_mantenimiento')->where('id', 12)->update([
            'base_km' => 120_000,
            'proximo_km' => 130_000,
        ]);
        $repository = new CodeIgniterReadingCorrectionRepository($this->database);

        $repository->synchronizeFinalizedWorkOrder(
            $this->workOrderReading(100_000, null),
            UsageMeasurement::from(95_000, null),
            82,
            9,
            'Corrección de kilometraje',
            null,
            new DateTimeImmutable('2026-12-15 10:00:00'),
        );

        $order = $this->database->table('ordenes_trabajo')->where('id', 44)->get()->getRowArray();
        $plan = $this->database->table('planes_mantenimiento')->where('id', 12)->get()->getRowArray();
        self::assertSame(95_000, (int) $order['km_salida']);
        self::assertSame(120_000, (int) $plan['base_km']);
        self::assertSame(130_000, (int) $plan['proximo_km']);
    }

    public function testHoursPlanRecalculatesWhenBaseMatchesAndProtectsLaterCycle(): void
    {
        $this->database->table('tipos_servicio')->where('id', 3)->update([
            'intervalo_km' => null,
            'intervalo_horas' => '250.0',
            'anticipacion_km' => null,
            'anticipacion_horas' => '10.0',
        ]);
        $this->database->table('planes_mantenimiento')->where('id', 12)->update([
            'intervalo_km' => null,
            'intervalo_horas' => '250.0',
            'anticipacion_km' => null,
            'anticipacion_horas' => '10.0',
            'base_km' => null,
            'proximo_km' => null,
            'base_horas' => '1000.0',
            'proximas_horas' => '1250.0',
        ]);
        $this->database->table('ordenes_trabajo')->where('id', 44)->update([
            'km_salida' => null,
            'horas_salida' => '1000.0',
        ]);
        $repository = new CodeIgniterReadingCorrectionRepository($this->database);

        $repository->synchronizeFinalizedWorkOrder(
            $this->workOrderReading(null, '1000.0'),
            UsageMeasurement::from(null, '900.5'),
            82,
            9,
            'Corrección de horómetro',
            null,
            new DateTimeImmutable('2026-12-15 10:00:00'),
        );

        $plan = $this->database->table('planes_mantenimiento')->where('id', 12)->get()->getRowArray();
        self::assertSame('900.5', (string) $plan['base_horas']);
        self::assertSame('1150.5', (string) $plan['proximas_horas']);

        // Un ciclo posterior ya cerro con 1200.0 h: la correccion vieja no lo pisa.
        $this->database->table('planes_mantenimiento')->where('id', 12)->update([
            'base_horas' => '1200.0',
            'proximas_horas' => '1450.0',
        ]);
        $this->database->table('ordenes_trabajo')->where('id', 44)->update([
            'horas_salida' => '1000.0',
        ]);

        $repository->synchronizeFinalizedWorkOrder(
            $this->workOrderReading(null, '1000.0'),
            UsageMeasurement::from(null, '900.5'),
            83,
            9,
            'Corrección de horómetro',
            null,
            new DateTimeImmutable('2026-12-15 11:00:00'),
        );

        $plan = $this->database->table('planes_mantenimiento')->where('id', 12)->get()->getRowArray();
        self::assertSame('1200.0', (string) $plan['base_horas']);
        self::assertSame('1450.0', (string) $plan['proximas_horas']);
    }

    private function workOrderReading(?int $kilometers, ?string $hours): EquipmentReading
    {
        return EquipmentReading::reconstitute(
            81,
            5,
            9,
            20,
            new DateTimeImmutable('2026-11-30 12:00:00'),
            UsageMeasurement::from($kilometers, $hours),
            EquipmentReading::WORK_ORDER,
            'OT#44',
            4,
            null,
            null,
            null,
            false,
            null,
            null,
            null,
        );
    }
}
