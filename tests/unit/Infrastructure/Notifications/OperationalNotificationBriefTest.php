<?php

declare(strict_types=1);

use App\Application\Notifications\Port\NotificationClock;
use App\Domain\Notifications\NotificationSeverity;
use App\Infrastructure\Notifications\CodeIgniterOperationalNotificationEventSource;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class OperationalNotificationBriefTest extends TestCase
{
    private const NOW = '2026-12-24 08:00:00';

    private BaseConnection $db;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('Los briefs del evento requieren sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->db->table('tipos_servicio')->insert(['id' => 1, 'nombre' => 'Servicio Motor']);
        $this->db->table('tipos_equipo')->insert(['id' => 1, 'controla_km' => 1, 'controla_horas' => 0]);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testExpirationBriefUsesRelativeDaysInHumanWords(): void
    {
        $this->db->table('tipos_vencimiento')->insert([
            'id' => 1, 'empresa_id' => 1, 'nombre' => 'VTV / ITV', 'dias_aviso_previo' => 30, 'deleted_at' => null,
        ]);
        $dates = [
            1 => ['2026-12-03', 'hace 21 días', 21],
            2 => ['2026-12-04', 'hace 20 días', 20],
            3 => ['2026-12-23', 'venció ayer', 1],
            4 => ['2026-12-24', 'vence hoy', 0],
            5 => ['2026-12-25', 'vence mañana', -1],
            6 => ['2026-12-29', 'faltan 5 días', -5],
        ];
        foreach ($dates as $id => [$date]) {
            $this->insertEquipment($id, 'EQ000' . $id, 0);
            $this->db->table('vencimientos')->insert([
                'id' => $id, 'empresa_id' => 1, 'sucursal_id' => 1, 'tipo_vencimiento_id' => 1,
                'sujeto_tipo' => 'EQUIPO', 'equipo_id' => $id, 'empleado_id' => null,
                'fecha_vencimiento' => $date, 'activo' => 1, 'deleted_at' => null,
            ]);
        }

        $events = $this->expirationEvents($this->source()->collect());

        foreach ($dates as $id => [$date, $detail, $urgency]) {
            $event = $events[$id] ?? null;
            self::assertNotNull($event, 'Falta el evento del vencimiento ' . $id);
            self::assertNotNull($event->brief());
            self::assertSame('EQ000' . $id, $event->brief()->subject());
            self::assertSame('VTV / ITV', $event->brief()->category());
            self::assertSame($detail, $event->brief()->detail());
            self::assertSame($urgency, $event->brief()->urgency());
            self::assertSame('VTV / ITV · vence el ' . (new DateTimeImmutable($date))->format('d/m/Y'), substr($event->summary(), 0, strlen('VTV / ITV · vence el ' . (new DateTimeImmutable($date))->format('d/m/Y'))));
        }
    }

    public function testPreventiveBriefDescribesTriggeringCriteriaWithDotThousands(): void
    {
        // Plan por km cerca: faltan 800 km.
        $this->insertEquipment(1, 'BEN6G63', 100000);
        $this->insertPlan(1, 1, ['intervalo_km' => 35000, 'base_km' => 65800, 'proximo_km' => 100800, 'anticipacion_km' => 2000]);
        // Plan por km cerca con miles: faltan 1.200 km.
        $this->insertEquipment(2, 'HLD283', 100000);
        $this->insertPlan(2, 2, ['intervalo_km' => 35000, 'base_km' => 66200, 'proximo_km' => 101200, 'anticipacion_km' => 2000]);
        // Plan vencido por km: pasado por 1.305 km.
        $this->insertEquipment(3, 'IUU5G88', 100000);
        $this->insertPlan(3, 3, ['intervalo_km' => 35000, 'base_km' => 63695, 'proximo_km' => 98695, 'anticipacion_km' => 2000]);
        // Plan por horas: faltan 40 h (250 h objetivo, 50 h de anticipación, 210 h actuales).
        $this->insertEquipment(4, 'HOR040', 0, 210.0);
        $this->insertPlan(4, 4, [
            'intervalo_horas' => 250, 'base_horas' => 0, 'proximas_horas' => 250, 'anticipacion_horas' => 50,
        ]);
        // Plan por fecha: vence en 5 días.
        $this->insertEquipment(5, 'FEC005', 0);
        $this->insertPlan(5, 5, [
            'intervalo_dias' => 365, 'base_fecha' => '2025-12-29', 'proxima_fecha' => '2026-12-29', 'anticipacion_dias' => 10,
        ]);
        // Varios disparadores a la vez.
        $this->insertEquipment(6, 'MULTI1', 100000, 210.0);
        $this->insertPlan(6, 6, [
            'intervalo_km' => 35000, 'base_km' => 65800, 'proximo_km' => 100800, 'anticipacion_km' => 2000,
            'intervalo_horas' => 250, 'base_horas' => 0, 'proximas_horas' => 250, 'anticipacion_horas' => 50,
            'intervalo_dias' => 365, 'base_fecha' => '2025-12-29', 'proxima_fecha' => '2026-12-29', 'anticipacion_dias' => 10,
        ]);

        $events = [];
        foreach ($this->source()->collect() as $event) {
            if (str_starts_with($event->type(), 'preventivo.')) {
                $events[(int) $event->entityId()] = $event;
            }
        }

        self::assertSame('faltan 800 km', $events[1]->brief()->detail());
        self::assertSame('faltan 1.200 km', $events[2]->brief()->detail());
        self::assertSame('pasado por 1.305 km', $events[3]->brief()->detail());
        self::assertSame('faltan 40 h', $events[4]->brief()->detail());
        self::assertSame('vence en 5 días', $events[5]->brief()->detail());
        self::assertSame('vence en 5 días / faltan 800 km / faltan 40 h', $events[6]->brief()->detail());
        self::assertSame('BEN6G63', $events[1]->brief()->subject());
        self::assertSame('Servicio Motor', $events[1]->brief()->category());
        self::assertSame(-800, $events[1]->brief()->urgency());
        self::assertSame(-1200, $events[2]->brief()->urgency());
        self::assertSame(1305, $events[3]->brief()->urgency());
        self::assertSame('preventivo.proximo', $events[1]->type());
        self::assertSame('preventivo.vencido', $events[3]->type());
    }

    public function testWarrantyEventIsValidAndKeyIsStableWhenKilometresChange(): void
    {
        $this->insertEquipment(1, 'WAR001', 99300);
        $this->db->table('ordenes_trabajo')->insert([
            'id' => 1, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => 'OT-0001',
            'estado' => 'ABIERTA', 'responsable_usuario_id' => null, 'fecha_objetivo' => null,
            'fecha_apertura' => '2026-12-01 08:00:00', 'motivo_espera' => null,
        ]);
        $this->db->table('orden_repuestos')->insert([
            'id' => 10, 'empresa_id' => 1, 'orden_id' => 1, 'descripcion' => 'Batería',
            'garantia_fecha' => null, 'garantia_km' => 100000, 'garantia_horas' => null,
        ]);

        $first = $this->warrantyEvents($this->source()->collect());
        self::assertCount(1, $first);
        $key = $first[0]->logicalKey();
        self::assertMatchesRegularExpression('/^[a-z0-9_.:-]+$/i', $key);
        self::assertLessThanOrEqual(190, strlen($key));
        self::assertStringContainsString(':repuesto:10:', $key);
        self::assertStringContainsString(':estado:proxima:', $key);
        self::assertStringContainsString(':limite_km:100000:', $key);
        self::assertNotNull($first[0]->brief());
        self::assertSame('WAR001', $first[0]->brief()->subject());
        self::assertSame('Batería · km restantes 700', $first[0]->brief()->detail());
        self::assertSame(NotificationSeverity::WARNING, $first[0]->severity());

        $this->db->table('equipos')->where('id', 1)->update(['km_actual' => 99400]);
        $second = $this->warrantyEvents($this->source()->collect());
        self::assertCount(1, $second);
        self::assertSame($key, $second[0]->logicalKey());
        self::assertSame('Batería · km restantes 600', $second[0]->brief()->detail());

        $this->db->table('equipos')->where('id', 1)->update(['km_actual' => 100500]);
        $third = $this->warrantyEvents($this->source()->collect());
        self::assertCount(1, $third);
        self::assertStringContainsString(':estado:vencida:', $third[0]->logicalKey());
        self::assertSame(NotificationSeverity::CRITICAL, $third[0]->severity());
    }

    public function testReadingAndWorkOrdersBriefsCarryShortSubjectAndDetail(): void
    {
        $this->insertEquipment(1, 'SINL01', 0);
        $this->db->table('ordenes_trabajo')->insertBatch([
            [
                'id' => 20, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => 'OT-0020',
                'estado' => 'EN_ESPERA_REPUESTOS', 'responsable_usuario_id' => 7,
                'fecha_objetivo' => '2026-12-25 10:00:00', 'fecha_apertura' => '2026-12-01 08:00:00',
                'motivo_espera' => 'Filtro',
            ],
            [
                'id' => 21, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => 'OT-0021',
                'estado' => 'ABIERTA', 'responsable_usuario_id' => null,
                'fecha_objetivo' => '2026-12-20 10:00:00', 'fecha_apertura' => '2026-12-01 08:00:00',
                'motivo_espera' => null,
            ],
        ]);

        $byType = [];
        foreach ($this->source()->collect() as $event) {
            $byType[$event->type() . ':' . $event->entityId()] = $event;
        }

        $stale = $byType['equipo.sin_lectura:1'];
        self::assertSame('SINL01', $stale->brief()->subject());
        self::assertSame('Nunca registró km', $stale->brief()->detail());

        $assigned = $byType['orden.asignada:20'];
        self::assertSame('OT-0020', $assigned->brief()->subject());
        self::assertSame('Equipo SINL01', $assigned->brief()->detail());

        $follow = $byType['orden.proxima_objetivo:20'];
        self::assertSame('OT-0020', $follow->brief()->subject());
        self::assertSame('Equipo SINL01 · objetivo 25/12', $follow->brief()->detail());

        $waiting = $byType['orden.espera_repuestos:20'];
        self::assertSame('OT-0020', $waiting->brief()->subject());
        self::assertSame('Equipo SINL01 · Filtro', $waiting->brief()->detail());

        $delayed = $byType['orden.demorada:21'];
        self::assertSame('OT-0021', $delayed->brief()->subject());
        self::assertSame('Equipo SINL01 · estado abierta', $delayed->brief()->detail());
        self::assertGreaterThan(0, $delayed->brief()->urgency());
    }

    public function testDelayedOrderBriefUsesHumanStatusAndKeepsStoredSummary(): void
    {
        $this->insertEquipment(1, 'SINL01', 0);
        $statuses = [
            31 => ['BORRADOR', 'borrador'],
            32 => ['EMITIDA', 'emitida'],
            33 => ['EN_PROCESO', 'en proceso'],
            34 => ['EN_ESPERA_REPUESTOS', 'esperando repuestos'],
        ];
        foreach ($statuses as $id => [$status]) {
            $this->db->table('ordenes_trabajo')->insert([
                'id' => $id, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => 'OT-00' . $id,
                'estado' => $status, 'responsable_usuario_id' => null,
                'fecha_objetivo' => '2026-12-20 10:00:00', 'fecha_apertura' => '2026-12-01 08:00:00', 'motivo_espera' => null,
            ]);
        }

        $events = [];
        foreach ($this->source()->collect() as $event) {
            if ($event->type() === 'orden.demorada') {
                $events[(int) $event->entityId()] = $event;
            }
        }

        foreach ($statuses as $id => [$status, $label]) {
            self::assertSame('Equipo SINL01 · estado ' . $label, $events[$id]->brief()->detail());
            self::assertStringContainsString('estado ' . $status, $events[$id]->summary());
        }
    }

    public function testPreventiveBriefReportsLimitReachedWhenDifferenceIsZero(): void
    {
        $this->insertEquipment(1, 'LIMIT1', 100000, 250.0);
        $this->insertPlan(1, 1, [
            'intervalo_km' => 35000, 'base_km' => 65000, 'proximo_km' => 100000, 'anticipacion_km' => 2000,
            'intervalo_horas' => 250, 'base_horas' => 0, 'proximas_horas' => 250, 'anticipacion_horas' => 50,
        ]);

        $events = [];
        foreach ($this->source()->collect() as $event) {
            if (str_starts_with($event->type(), 'preventivo.')) {
                $events[(int) $event->entityId()] = $event;
            }
        }

        self::assertSame('preventivo.vencido', $events[1]->type());
        self::assertSame('llegó al límite de km / llegó al límite de horas', $events[1]->brief()->detail());
    }

    public function testWarrantyIsCriticalWhenAnyLimitIsPassed(): void
    {
        $this->insertEquipment(1, 'WAR002', 99900);
        $this->db->table('ordenes_trabajo')->insert([
            'id' => 2, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => 'OT-0002',
            'estado' => 'ABIERTA', 'responsable_usuario_id' => null, 'fecha_objetivo' => null,
            'fecha_apertura' => '2026-12-01 08:00:00', 'motivo_espera' => null,
        ]);
        $this->db->table('orden_repuestos')->insert([
            'id' => 11, 'empresa_id' => 1, 'orden_id' => 2, 'descripcion' => 'Batería',
            'garantia_fecha' => '2026-12-20', 'garantia_km' => 100000, 'garantia_horas' => null,
        ]);

        $events = $this->warrantyEvents($this->source()->collect());

        self::assertCount(1, $events);
        self::assertSame(NotificationSeverity::CRITICAL, $events[0]->severity());
        self::assertStringContainsString(':estado:vencida:', $events[0]->logicalKey());
    }

    public function testEmptyEquipmentCodeAndOrderNumberUseFallbackSubjects(): void
    {
        $this->insertEquipment(1, '', 0);
        $this->db->table('ordenes_trabajo')->insert([
            'id' => 30, 'empresa_id' => 1, 'sucursal_id' => 1, 'equipo_id' => 1, 'numero' => '',
            'estado' => 'EN_PROCESO', 'responsable_usuario_id' => 7,
            'fecha_objetivo' => '2026-12-25 10:00:00', 'fecha_apertura' => '2026-12-01 08:00:00', 'motivo_espera' => null,
        ]);

        $byType = [];
        foreach ($this->source()->collect() as $event) {
            $byType[$event->type() . ':' . $event->entityId()] = $event;
        }

        self::assertArrayHasKey('equipo.sin_lectura:1', $byType);
        self::assertSame('Equipo #1', $byType['equipo.sin_lectura:1']->brief()->subject());
        self::assertArrayHasKey('orden.asignada:30', $byType);
        self::assertSame('Orden #30', $byType['orden.asignada:30']->brief()->subject());
        self::assertArrayHasKey('orden.proxima_objetivo:30', $byType);
        self::assertSame('Orden #30', $byType['orden.proxima_objetivo:30']->brief()->subject());
    }

    private function source(): CodeIgniterOperationalNotificationEventSource
    {
        return new CodeIgniterOperationalNotificationEventSource(
            new BriefSourceTestClock(new DateTimeImmutable(self::NOW)),
            30,
            5,
            2,
            $this->db,
        );
    }

    /** @return array<int,\App\Domain\Notifications\NotifiableEvent> */
    private function expirationEvents(array $events): array
    {
        $result = [];
        foreach ($events as $event) {
            if (in_array($event->type(), ['equipo.vencimiento_vencido', 'equipo.vencimiento_proximo'], true)) {
                $result[(int) $event->entityId()] = $event;
            }
        }
        return $result;
    }

    /** @return list<\App\Domain\Notifications\NotifiableEvent> */
    private function warrantyEvents(array $events): array
    {
        return array_values(array_filter($events, static fn ($event): bool => $event->type() === 'garantia.proxima'));
    }

    private function insertEquipment(int $id, string $code, int $km, ?float $hours = null): void
    {
        $this->db->table('equipos')->insert([
            'id' => $id, 'empresa_id' => 1, 'sucursal_id' => 1, 'tipo_equipo_id' => 1,
            'codigo' => $code, 'km_actual' => $km, 'horas_actuales' => $hours,
            'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
    }

    /** @param array<string,mixed> $overrides */
    private function insertPlan(int $id, int $equipmentId, array $overrides): void
    {
        $row = array_merge([
            'id' => $id, 'empresa_id' => 1, 'equipo_id' => $equipmentId, 'tipo_servicio_id' => 1,
            'intervalo_km' => null, 'intervalo_horas' => null, 'intervalo_dias' => null,
            'anticipacion_km' => null, 'anticipacion_horas' => null, 'anticipacion_dias' => null,
            'base_km' => null, 'base_horas' => null, 'base_fecha' => null,
            'proximo_km' => null, 'proximas_horas' => null, 'proxima_fecha' => null,
            'prioridad' => 'ALTA', 'activo' => 1, 'deleted_at' => null, 'observaciones' => null,
        ], $overrides);
        $this->db->table('planes_mantenimiento')->insert($row);
    }

    private function createSchema(): void
    {
        $statements = [
            'CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, controla_km INTEGER NOT NULL, controla_horas INTEGER NOT NULL)',
            'CREATE TABLE equipos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
                tipo_equipo_id INTEGER NOT NULL, codigo TEXT NOT NULL, km_actual INTEGER NULL,
                horas_actuales DECIMAL NULL, estado TEXT NOT NULL, deleted_at TEXT NULL
            )',
            'CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL)',
            'CREATE TABLE planes_mantenimiento (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, equipo_id INTEGER NOT NULL,
                tipo_servicio_id INTEGER NOT NULL, intervalo_km INTEGER NULL, intervalo_horas DECIMAL NULL,
                intervalo_dias INTEGER NULL, anticipacion_km INTEGER NULL, anticipacion_horas DECIMAL NULL,
                anticipacion_dias INTEGER NULL, base_km INTEGER NULL, base_horas DECIMAL NULL,
                base_fecha TEXT NULL, proximo_km INTEGER NULL, proximas_horas DECIMAL NULL,
                proxima_fecha TEXT NULL, prioridad TEXT NOT NULL, activo INTEGER NOT NULL,
                observaciones TEXT NULL, deleted_at TEXT NULL
            )',
            'CREATE TABLE lecturas_equipo (
                id INTEGER PRIMARY KEY, equipo_id INTEGER NOT NULL, empresa_id INTEGER NOT NULL,
                fecha_lectura TEXT NOT NULL, kilometraje INTEGER NULL, horometro DECIMAL NULL,
                anulada INTEGER NOT NULL
            )',
            'CREATE TABLE ordenes_trabajo (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL,
                equipo_id INTEGER NOT NULL, numero TEXT NOT NULL, estado TEXT NOT NULL,
                responsable_usuario_id INTEGER NULL, fecha_objetivo TEXT NULL,
                fecha_apertura TEXT NULL, motivo_espera TEXT NULL
            )',
            'CREATE TABLE orden_repuestos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, orden_id INTEGER NOT NULL,
                descripcion TEXT NOT NULL, garantia_fecha TEXT NULL, garantia_km INTEGER NULL,
                garantia_horas DECIMAL NULL
            )',
            'CREATE TABLE tipos_vencimiento (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT NOT NULL,
                dias_aviso_previo INTEGER NULL, deleted_at TEXT NULL
            )',
            'CREATE TABLE vencimientos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NULL,
                tipo_vencimiento_id INTEGER NOT NULL, sujeto_tipo TEXT NOT NULL,
                equipo_id INTEGER NULL, empleado_id INTEGER NULL, fecha_vencimiento TEXT NOT NULL,
                activo INTEGER NOT NULL, deleted_at TEXT NULL
            )',
            'CREATE TABLE empleados (
                id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT NULL, apellido TEXT NULL
            )',
        ];
        foreach ($statements as $sql) {
            $this->db->query($sql);
        }
    }
}

final class BriefSourceTestClock implements NotificationClock
{
    public function __construct(private DateTimeImmutable $now) {}

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
