<?php

declare(strict_types=1);

use App\Application\Trips\GetOperationalTripsDashboard;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;

/**
 * Tablero de viajes operativos por HTTP, con sesión autenticada.
 *
 * Se arma la identidad con las tablas reales y el esquema mínimo de viajes
 * que lee el read model del tablero. La vista `app` no puede renderizarse en
 * la suite (layout plano), así que el renderer captura el payload que el
 * controlador entrega: routing, filtros, sesión, caso de uso y adaptadores
 * son los reales (mismo patrón que NeumaticGomeriaHttpTest).
 */
final class OperationalTripsDashboardHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private BaseConnection $database;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El tablero de viajes por HTTP requiere sqlite3.');
        }

        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->buildIdentitySchema();
        $this->buildTripsSchema();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->dropTables();
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }

        parent::tearDown();
    }

    public function testDashboardServiceIsWired(): void
    {
        self::assertInstanceOf(GetOperationalTripsDashboard::class, service('getOperationalTripsDashboard'));
    }

    public function testAnonymousCannotOpenOperationalTripsDashboard(): void
    {
        $this->get('viajes/operativos/dashboard')->assertRedirect();
    }

    public function testDashboardWithDriverFilterReturnsHisClosedTrips(): void
    {
        $renderer = new DashboardPayloadCapturingRenderer();
        Services::injectMock('renderer', $renderer);

        $this->withSession(['usuario_id' => 12]);
        $response = $this->get('viajes/operativos/dashboard?chofer=11');

        $response->assertStatus(200);
        $data = $renderer->data['appPayload']['data'] ?? null;
        self::assertIsArray($data);

        // El viaje 4 es del mismo chofer pero de la sucursal 20, fuera del
        // alcance del usuario: nunca aparece.
        self::assertSame([3, 2], array_column($data['closedTrips'], 'id'));
        self::assertSame(2, $data['closedTripsTotal']);
        self::assertTrue($data['closedTrips'][0]['liquidacion_pagada']);
        self::assertFalse($data['closedTrips'][1]['liquidacion_pagada']);
        self::assertSame('Finalizado', $data['closedTrips'][0]['estado_label']);
        self::assertSame([1], array_column($data['currentTrips'], 'id'));
        self::assertStringContainsString('chofer=11', (string) $data['links']['driverTrips']);
    }

    public function testProfitabilityIsClosedAndHiddenWithoutTheEconomicsPermission(): void
    {
        $this->withSession(['usuario_id' => 12]);
        $this->get('viajes/rentabilidad')->assertStatus(403);

        $renderer = new DashboardPayloadCapturingRenderer();
        Services::injectMock('renderer', $renderer);
        $this->withSession(['usuario_id' => 12]);
        $this->get('viajes/operativos/dashboard')->assertStatus(200);
        $payload = json_encode($renderer->data['appPayload'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('viajes/operativos', $payload);
        self::assertStringNotContainsString('viajes/rentabilidad', $payload);
    }

    private function buildIdentitySchema(): void
    {
        $this->dropTables();

        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, razon_social TEXT NULL, nombre_fantasia TEXT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE empresa_configuracion_presentacion (empresa_id INTEGER NOT NULL, frontend_profile VARCHAR(50) NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo VARCHAR(20) NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL, UNIQUE (empresa_id, id))');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, nombre TEXT NOT NULL, email TEXT NULL, password_hash TEXT NULL, es_superadmin INTEGER NOT NULL DEFAULT 0, activo INTEGER NOT NULL DEFAULT 1, ultimo_acceso DATETIME NULL, deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, descripcion TEXT NULL)');
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY, clave TEXT NOT NULL UNIQUE, descripcion TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_roles (usuario_id INTEGER NOT NULL, rol_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE rol_permisos (rol_id INTEGER NOT NULL, permiso_id INTEGER NOT NULL, created_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_sucursales (usuario_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL)');

        $this->database->table('empresas')->insert(['id' => 5, 'nombre' => 'Empresa', 'razon_social' => 'Empresa S.A.', 'estado' => 1]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'codigo' => 'AR', 'nombre' => 'Argentina', 'estado' => 1],
            ['id' => 20, 'empresa_id' => 5, 'codigo' => 'BR', 'nombre' => 'Brasil', 'estado' => 1],
        ]);
        $this->database->table('usuarios')->insert([
            'id' => 12, 'empresa_id' => 5, 'nombre' => 'Operador', 'email' => 'operador@example.test', 'activo' => 1,
        ]);
        $this->database->table('roles')->insert(['id' => 1, 'nombre' => 'Operador']);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'viajes.ver'],
            ['id' => 2, 'clave' => 'viajes.operar'],
        ]);
        $this->database->table('usuario_roles')->insert(['usuario_id' => 12, 'rol_id' => 1]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1, 'created_at' => '2026-01-01 00:00:00'],
            ['rol_id' => 1, 'permiso_id' => 2, 'created_at' => '2026-01-01 00:00:00'],
        ]);
        $this->database->table('usuario_sucursales')->insert(['usuario_id' => 12, 'sucursal_id' => 10]);
    }

    private function buildTripsSchema(): void
    {
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT, patente TEXT)');
        $this->database->query('CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, apellido TEXT)');
        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)');
        $this->database->query('CREATE TABLE viajes_operativos (
            id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, numero INTEGER, estado TEXT,
            fecha_salida_planificada TEXT, fecha_regreso_planificada TEXT, fecha_salida_real TEXT NULL,
            fecha_regreso_real TEXT NULL, km_salida INTEGER NULL, km_regreso INTEGER NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_combustible (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, litros REAL,
            destino TEXT NOT NULL DEFAULT \'TRACTOR\', importe_ars REAL NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_gastos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, importe_ars REAL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_tramos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, orden INTEGER, cliente_id INTEGER NULL,
            origen TEXT, destino TEXT, flete_facturacion_ars REAL, anulado_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_asignaciones (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, rol TEXT,
            equipo_id INTEGER NULL, empleado_id INTEGER NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_paradas (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, orden INTEGER, ubicacion TEXT
        )');
        // Tipos reales de la migración 2026-12-03 (INT / DECIMAL(18,4) / DATETIME).
        $this->database->query('CREATE TABLE viaje_operativo_liquidaciones (
            id INTEGER PRIMARY KEY, empresa_id INT NOT NULL, sucursal_id INT NOT NULL, viaje_id INT NOT NULL,
            empleado_id INT NOT NULL, fecha_pago DATETIME NOT NULL, comision_ars DECIMAL(18,4) DEFAULT 0,
            otros_haberes_ars DECIMAL(18,4) DEFAULT 0, gastos_chofer_ars DECIMAL(18,4) DEFAULT 0,
            anticipos_ars DECIMAL(18,4) DEFAULT 0, caja_ars DECIMAL(18,4) DEFAULT 0, total_ars DECIMAL(18,4) DEFAULT 0,
            medio_pago_id INT NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL,
            pagado_por INT NOT NULL, created_at DATETIME NULL, updated_at DATETIME NULL,
            anulado_at DATETIME NULL, anulado_por INT NULL, motivo_anulacion VARCHAR(500) NULL
        )');

        $this->database->table('equipos')->insert(['id' => 7, 'empresa_id' => 5, 'codigo' => 'T01', 'patente' => 'AA111AA']);
        $this->database->table('empleados')->insert(['id' => 11, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez']);
        $this->database->table('clientes')->insert(['id' => 3, 'empresa_id' => 5, 'nombre' => 'Cliente Sur']);
        $this->database->table('viajes_operativos')->insertBatch([
            [
                'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 11, 'estado' => 'EN_CURSO',
                'fecha_salida_planificada' => '2026-10-01 08:00:00', 'fecha_regreso_planificada' => '2026-10-03 18:00:00',
                'fecha_salida_real' => '2026-10-01 08:00:00', 'fecha_regreso_real' => null, 'km_salida' => 1000, 'km_regreso' => null,
            ],
            [
                'id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 12, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-10-10 08:00:00', 'fecha_regreso_planificada' => '2026-10-11 18:00:00',
                'fecha_salida_real' => '2026-10-10 08:00:00', 'fecha_regreso_real' => '2026-10-11 18:00:00', 'km_salida' => 1000, 'km_regreso' => 1600,
            ],
            [
                'id' => 3, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 13, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-11-01 08:00:00', 'fecha_regreso_planificada' => '2026-11-02 18:00:00',
                'fecha_salida_real' => '2026-11-01 08:00:00', 'fecha_regreso_real' => '2026-11-02 18:00:00', 'km_salida' => 2000, 'km_regreso' => 2600,
            ],
            [
                'id' => 4, 'empresa_id' => 5, 'sucursal_id' => 20, 'numero' => 14, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-12-01 08:00:00', 'fecha_regreso_planificada' => '2026-12-02 18:00:00',
                'fecha_salida_real' => '2026-12-01 08:00:00', 'fecha_regreso_real' => '2026-12-02 18:00:00', 'km_salida' => 3000, 'km_regreso' => 3600,
            ],
        ]);
        $assignment = static fn (int $id, int $viajeId, string $rol, ?int $equipoId, ?int $empleadoId): array => [
            'id' => $id, 'viaje_id' => $viajeId, 'empresa_id' => 5, 'rol' => $rol,
            'equipo_id' => $equipoId, 'empleado_id' => $empleadoId,
        ];
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            $assignment(1, 1, 'TRACTOR', 7, null),
            $assignment(2, 1, 'CHOFER', null, 11),
            $assignment(3, 2, 'TRACTOR', 7, null),
            $assignment(4, 2, 'CHOFER', null, 11),
            $assignment(5, 3, 'CHOFER', null, 11),
            $assignment(6, 4, 'CHOFER', null, 11),
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'flete_facturacion_ars' => 500000],
            ['id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'flete_facturacion_ars' => 900000],
            ['id' => 3, 'viaje_id' => 3, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Mendoza', 'destino' => 'Rosario', 'flete_facturacion_ars' => 800000],
            ['id' => 4, 'viaje_id' => 4, 'empresa_id' => 5, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Brasil', 'flete_facturacion_ars' => 700000],
        ]);
        $payment = static fn (int $id, int $viajeId, ?string $anuladoAt): array => [
            'id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => $viajeId,
            'empleado_id' => 11, 'fecha_pago' => '2026-12-01 10:00:00', 'pagado_por' => 12,
            'anulado_at' => $anuladoAt,
        ];
        $this->database->table('viaje_operativo_liquidaciones')->insertBatch([
            $payment(1, 3, null),
            // Pagada y revertida: el viaje 2 queda pendiente de pago.
            $payment(2, 2, '2026-12-02 10:00:00'),
        ]);
    }

    private function dropTables(): void
    {
        $tables = [
            'viaje_operativo_liquidaciones', 'viaje_operativo_paradas', 'viaje_operativo_asignaciones',
            'viaje_operativo_tramos', 'viaje_operativo_gastos', 'viaje_operativo_combustible',
            'viajes_operativos', 'clientes', 'empleados', 'equipos',
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas',
        ];

        $forge = Database::forge($this->database);
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }
    }
}

/**
 * Renderer que conserva los datos que el controlador entrega a la vista.
 * Igual que en NeumaticGomeriaHttpTest: la vista real no puede renderizarse
 * en la suite con el layout plano.
 */
final class DashboardPayloadCapturingRenderer implements RendererInterface
{
    /** @var array<string, mixed> */
    public array $data = [];

    public function render(string $view, ?array $options = null, bool $saveData = false): string
    {
        return (string) json_encode($this->data);
    }

    public function renderString(string $view, ?array $options = null, bool $saveData = false): string
    {
        return $this->render($view, $options, $saveData);
    }

    public function setData(array $data = [], ?string $context = null): self
    {
        $this->data = $data;

        return $this;
    }

    public function setVar(string $name, $value = null, ?string $context = null): self
    {
        $this->data = $value;

        return $this;
    }

    public function resetData(): self
    {
        $this->data = [];

        return $this;
    }
}
