<?php

declare(strict_types=1);

use App\Application\Notifications\Port\NotificationClock;
use App\Domain\Notifications\NotifiableEvent;
use App\Infrastructure\Notifications\CodeIgniterOperationalNotificationEventSource;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class ReadingAttentionNotificationEventSourceTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del evento requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
        ], false);

        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, controla_km INTEGER, controla_horas INTEGER)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER, codigo VARCHAR(50), estado VARCHAR(20), deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE lecturas_equipo (id INTEGER PRIMARY KEY, empresa_id INTEGER, equipo_id INTEGER, fecha_lectura DATETIME, kilometraje BIGINT NULL, horometro DECIMAL(12,1) NULL, anulada INTEGER)');

        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'controla_km' => 1, 'controla_horas' => 0],
            ['id' => 2, 'controla_km' => 0, 'controla_horas' => 0],
            ['id' => 3, 'controla_km' => 0, 'controla_horas' => 1],
            ['id' => 4, 'controla_km' => 1, 'controla_horas' => 1],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'KM-SIN', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'KM-OK', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'KM-VIEJO', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 2, 'codigo' => 'SIN-CONTROL', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 3, 'codigo' => 'HORAS-OK', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 15, 'empresa_id' => 5, 'sucursal_id' => 9, 'tipo_equipo_id' => 4, 'codigo' => 'AMBAS-FALTA', 'estado' => 'ACTIVO', 'deleted_at' => null],
        ]);
        $this->database->table('lecturas_equipo')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'equipo_id' => 10, 'fecha_lectura' => '2026-08-07 10:00:00', 'kilometraje' => null, 'horometro' => 10.0, 'anulada' => 0],
            ['id' => 2, 'empresa_id' => 5, 'equipo_id' => 11, 'fecha_lectura' => '2026-08-07 10:00:00', 'kilometraje' => 1000, 'horometro' => null, 'anulada' => 0],
            ['id' => 3, 'empresa_id' => 5, 'equipo_id' => 12, 'fecha_lectura' => '2026-07-20 10:00:00', 'kilometraje' => 2000, 'horometro' => null, 'anulada' => 0],
            ['id' => 4, 'empresa_id' => 5, 'equipo_id' => 14, 'fecha_lectura' => '2026-08-07 10:00:00', 'kilometraje' => null, 'horometro' => 20.0, 'anulada' => 0],
            ['id' => 5, 'empresa_id' => 5, 'equipo_id' => 15, 'fecha_lectura' => '2026-08-07 10:00:00', 'kilometraje' => 3000, 'horometro' => null, 'anulada' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testOnlyControlledDimensionsGenerateReadingEvents(): void
    {
        $source = new CodeIgniterOperationalNotificationEventSource(
            new ReadingAttentionClockFake(new DateTimeImmutable('2026-08-08 09:00:00')),
            7,
            5,
            2,
            $this->database,
        );

        $method = new ReflectionMethod($source, 'staleReadingEvents');
        $method->setAccessible(true);
        /** @var list<NotifiableEvent> $events */
        $events = $method->invoke($source);

        self::assertSame(['10', '12', '15'], array_map(static fn (NotifiableEvent $event): string => $event->entityId(), $events));
        self::assertSame([
            'Nunca registró km',
            'Hace 19 días que no registra km · Última lectura: 20/07/2026 10:00',
            'Nunca registró horas',
        ], array_map(static fn (NotifiableEvent $event): string => $event->summary(), $events));
        self::assertStringContainsString('dim:KM', $events[0]->logicalKey());
        self::assertStringContainsString('dim:HORAS', $events[2]->logicalKey());
    }
}

final class ReadingAttentionClockFake implements NotificationClock
{
    public function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
