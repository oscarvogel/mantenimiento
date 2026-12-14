<?php

declare(strict_types=1);

use App\Infrastructure\ReadingControl\CodeIgniterTelemetryReadingLookup;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterTelemetryReadingLookupTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La lectura de telemetría requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => '',
            'DBDebug' => true,
            'foreignKeys' => false,
        ], false);

        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre TEXT, controla_km INTEGER, controla_horas INTEGER, activo INTEGER)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, estado INTEGER, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER, codigo TEXT, km_actual INTEGER NULL, estado TEXT, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE lecturas_equipo (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER, fecha_lectura TEXT, kilometraje INTEGER NULL, horometro REAL NULL, origen TEXT, usuario_id INTEGER NULL, anulada INTEGER)');
        $this->database->query('CREATE TABLE integraciones_telemetria (id INTEGER PRIMARY KEY, empresa_id INTEGER, proveedor TEXT, nombre TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE equipo_telemetria (id INTEGER PRIMARY KEY, empresa_id INTEGER, integracion_id INTEGER, equipo_id INTEGER, unidad_externa TEXT, rol TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE telematia_ultima_lectura (id INTEGER PRIMARY KEY, empresa_id INTEGER, integracion_id INTEGER, equipo_id INTEGER, unidad_externa TEXT, proveedor TEXT, observada_en TEXT, kilometraje INTEGER NULL, ausente INTEGER)');

        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'nombre' => 'Camión', 'controla_km' => 1, 'controla_horas' => 0, 'activo' => 1],
            ['id' => 2, 'nombre' => 'Semirremolque', 'controla_km' => 0, 'controla_horas' => 0, 'activo' => 1],
        ]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 7, 'empresa_id' => 5, 'nombre' => 'Central', 'estado' => 1, 'deleted_at' => null],
            ['id' => 9, 'empresa_id' => 99, 'nombre' => 'Otra', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'sucursal_id' => 7, 'tipo_equipo_id' => 1, 'codigo' => 'CAM-01', 'km_actual' => 100000, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 11, 'empresa_id' => 5, 'sucursal_id' => 7, 'tipo_equipo_id' => 1, 'codigo' => 'CAM-02', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 12, 'empresa_id' => 5, 'sucursal_id' => 7, 'tipo_equipo_id' => 2, 'codigo' => 'SEMI-01', 'km_actual' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 20, 'empresa_id' => 99, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'OTRO-01', 'km_actual' => 50000, 'estado' => 'ACTIVO', 'deleted_at' => null],
        ]);
        $this->database->table('lecturas_equipo')->insertBatch([
            ['id' => 100, 'empresa_id' => 5, 'sucursal_id' => 7, 'equipo_id' => 10, 'fecha_lectura' => '2026-12-01 08:00:00', 'kilometraje' => 100000, 'horometro' => null, 'origen' => 'QR_ANONIMO', 'usuario_id' => null, 'anulada' => 0],
            ['id' => 101, 'empresa_id' => 5, 'sucursal_id' => 7, 'equipo_id' => 10, 'fecha_lectura' => '2026-12-02 08:00:00', 'kilometraje' => 999999, 'horometro' => null, 'origen' => 'QR_ANONIMO', 'usuario_id' => null, 'anulada' => 1],
        ]);
        $this->database->table('integraciones_telemetria')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'proveedor' => 'wialon', 'nombre' => 'Obersat', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 5, 'proveedor' => 'autotrac', 'nombre' => 'Autotrac', 'activo' => 1],
            ['id' => 3, 'empresa_id' => 5, 'proveedor' => 'wialon', 'nombre' => 'Vieja', 'activo' => 0],
            ['id' => 4, 'empresa_id' => 99, 'proveedor' => 'wialon', 'nombre' => 'Otra empresa', 'activo' => 1],
        ]);
        $this->database->table('equipo_telemetria')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'integracion_id' => 1, 'equipo_id' => 10, 'unidad_externa' => 'U-10', 'rol' => 'PRINCIPAL', 'activo' => 1],
            ['id' => 2, 'empresa_id' => 5, 'integracion_id' => 2, 'equipo_id' => 10, 'unidad_externa' => 'A-10', 'rol' => 'SECUNDARIA', 'activo' => 1],
            ['id' => 3, 'empresa_id' => 5, 'integracion_id' => 3, 'equipo_id' => 10, 'unidad_externa' => 'V-10', 'rol' => 'PRINCIPAL', 'activo' => 1],
            ['id' => 4, 'empresa_id' => 5, 'integracion_id' => 1, 'equipo_id' => 11, 'unidad_externa' => 'U-11', 'rol' => 'PRINCIPAL', 'activo' => 1],
            ['id' => 5, 'empresa_id' => 5, 'integracion_id' => 1, 'equipo_id' => 11, 'unidad_externa' => 'U-11-old', 'rol' => 'PRINCIPAL', 'activo' => 0],
            ['id' => 6, 'empresa_id' => 99, 'integracion_id' => 4, 'equipo_id' => 20, 'unidad_externa' => 'U-20', 'rol' => 'PRINCIPAL', 'activo' => 1],
        ]);
        $this->database->table('telematia_ultima_lectura')->insertBatch([
            ['id' => 1, 'empresa_id' => 5, 'integracion_id' => 1, 'equipo_id' => 10, 'unidad_externa' => 'U-10', 'proveedor' => 'wialon', 'observada_en' => '2026-12-14 08:00:00', 'kilometraje' => 105000, 'ausente' => 0],
            ['id' => 2, 'empresa_id' => 5, 'integracion_id' => 2, 'equipo_id' => 10, 'unidad_externa' => 'A-10', 'proveedor' => 'autotrac', 'observada_en' => '2026-12-14 09:00:00', 'kilometraje' => 106000, 'ausente' => 0],
            ['id' => 3, 'empresa_id' => 5, 'integracion_id' => 3, 'equipo_id' => 10, 'unidad_externa' => 'V-10', 'proveedor' => 'wialon', 'observada_en' => '2026-12-14 10:00:00', 'kilometraje' => 999999, 'ausente' => 0],
            ['id' => 4, 'empresa_id' => 5, 'integracion_id' => 1, 'equipo_id' => 11, 'unidad_externa' => 'U-11', 'proveedor' => 'wialon', 'observada_en' => '2026-12-14 08:00:00', 'kilometraje' => 441487, 'ausente' => 1],
            ['id' => 5, 'empresa_id' => 99, 'integracion_id' => 4, 'equipo_id' => 20, 'unidad_externa' => 'U-20', 'proveedor' => 'wialon', 'observada_en' => '2026-12-14 08:00:00', 'kilometraje' => 52000, 'ausente' => 0],
        ]);
    }

    public function testPrefersPrincipalActiveLinkAndRespectsCompanyScope(): void
    {
        $lookup = new CodeIgniterTelemetryReadingLookup($this->database);
        $snapshots = $lookup->snapshotsFor(5, [10, 11, 20]);

        self::assertArrayHasKey(10, $snapshots);
        self::assertArrayHasKey(11, $snapshots);
        self::assertArrayNotHasKey(20, $snapshots, 'No debe filtrar datos de otra empresa.');
        self::assertSame(105000, $snapshots[10]->kilometers, 'Debe preferir el vínculo principal activo.');
        self::assertSame('wialon', $snapshots[10]->provider);
        self::assertSame('U-10', $snapshots[10]->externalUnitId);
        self::assertFalse($snapshots[10]->absent);
        self::assertSame(441487, $snapshots[11]->kilometers);
        self::assertTrue($snapshots[11]->absent);
    }

    public function testTargetReturnsCurrentKmAndLatestNonAnnulledReading(): void
    {
        $lookup = new CodeIgniterTelemetryReadingLookup($this->database);

        $target = $lookup->target(5, 10);

        self::assertNotNull($target);
        self::assertSame(7, $target->branchId);
        self::assertSame('CAM-01', $target->equipmentCode);
        self::assertSame(100000, $target->currentKm);
        self::assertSame('2026-12-01 08:00:00', $target->lastReadingAt?->format('Y-m-d H:i:s'));
        self::assertSame(105000, $target->snapshot?->kilometers);
    }

    public function testTargetExcludesNonKmEquipmentAndOtherCompanies(): void
    {
        $lookup = new CodeIgniterTelemetryReadingLookup($this->database);

        self::assertNull($lookup->target(5, 12), 'Un semirremolque 0/0 no participa.');
        self::assertNull($lookup->target(5, 20), 'Un equipo de otra empresa no existe para este alcance.');
        self::assertNull($lookup->target(5, 999));
    }
}
