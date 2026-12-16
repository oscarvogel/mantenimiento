<?php

declare(strict_types=1);

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;

/**
 * Costos aplicados por concepto en la ficha y la impresión de OT, por HTTP.
 *
 * La sesión y el actor se cargan con las tablas reales de identidad; el esquema
 * mínimo de OT replica los nombres y tipos de las migraciones. En SQLite las
 * columnas DECIMAL se declaran TEXT para pasar por el mismo contrato que MySQL.
 */
final class WorkOrderCostLinesHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private BaseConnection $database;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('Los costos aplicados de OT por HTTP requieren sqlite3.');
        }

        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->registerMySqlDateFunctions();
        $this->buildSchema();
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

    public function testOrdersIndexExposesCostLinesScopedToCompanyAndBranch(): void
    {
        $renderer = new WorkOrderCostLinesCapturingRenderer();
        Services::injectMock('renderer', $renderer);

        $this->actingAs(12);
        $response = $this->get('mantenimiento/ordenes');

        $response->assertStatus(200);
        $orders = $renderer->data['appPayload']['data']['orders'] ?? [];
        self::assertIsArray($orders);
        self::assertSame([301, 302], array_column($orders, 'id'), 'Solo las OT de la empresa y sucursal del actor.');

        $byId = [];
        foreach ($orders as $order) {
            $byId[$order['id']] = $order;
        }

        self::assertSame([
            [
                'category' => 'MANO_OBRA',
                'name' => 'Mano de obra mecánica',
                'quantity' => 2.5,
                'unitPrice' => 10000.0,
                'amount' => 25000.0,
                'priceOrigin' => 'LISTA',
            ],
            [
                'category' => 'REPUESTO',
                'name' => 'Filtro de aceite',
                'quantity' => 1.0,
                'unitPrice' => 4500.5,
                'amount' => 4500.5,
                'priceOrigin' => 'AJUSTADO',
            ],
        ], $byId[301]['costLines']);
        self::assertSame([], $byId[302]['costLines']);
    }

    public function testPrintShowsAppliedCostsForOrderWithSnapshot(): void
    {
        $this->actingAs(12);
        $response = $this->get('mantenimiento/ordenes/301/imprimir');

        $response->assertStatus(200);
        $body = $response->getBody();
        self::assertStringContainsString('Costos aplicados', $body);
        self::assertStringContainsString('Mano de obra', $body);
        self::assertStringContainsString('Mano de obra mecánica', $body);
        self::assertStringContainsString('Lista', $body);
        self::assertStringContainsString('$ 25.000,00', $body);
        self::assertStringContainsString('Repuesto', $body);
        self::assertStringContainsString('Filtro de aceite', $body);
        self::assertStringContainsString('Ajustado', $body);
        self::assertStringContainsString('$ 4.500,50', $body);
        self::assertStringNotContainsString('Concepto ajeno', $body);
    }

    public function testPrintWithoutSnapshotDoesNotRenderAppliedCosts(): void
    {
        $this->actingAs(12);
        $response = $this->get('mantenimiento/ordenes/302/imprimir');

        $response->assertStatus(200);
        $body = $response->getBody();
        self::assertStringContainsString('Costos del servicio', $body);
        self::assertStringNotContainsString('Costos aplicados', $body);
    }

    public function testPrintOfAnotherCompanyOrBranchOrderReturnsNotFound(): void
    {
        $this->actingAs(12);

        $this->get('mantenimiento/ordenes/303/imprimir')->assertStatus(404);
        $this->get('mantenimiento/ordenes/304/imprimir')->assertStatus(404);
    }

    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    private function registerMySqlDateFunctions(): void
    {
        $this->database->initialize();
        $sqlite = $this->database->getConnection();
        if (! $sqlite instanceof \SQLite3) {
            return;
        }

        $sqlite->createFunction('CURDATE', static fn (): string => date('Y-m-d'));
        $sqlite->createFunction('DATEDIFF', static function (?string $end, ?string $start): ?int {
            if ($end === null || $start === null || $end === '' || $start === '') {
                return null;
            }
            $endTs = strtotime($end . ' 00:00:00');
            $startTs = strtotime($start . ' 00:00:00');
            if ($endTs === false || $startTs === false) {
                return null;
            }

            return (int) round(($endTs - $startTs) / 86400);
        });
    }

    private function buildSchema(): void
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

        $this->database->query(
            'CREATE TABLE ordenes_trabajo (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER,
                numero TEXT, origen TEXT, prioridad TEXT, estado TEXT, responsable_usuario_id INTEGER NULL,
                tipo_servicio_id INTEGER NULL, fecha_apertura TEXT, fecha_inicio TEXT NULL, fecha_finalizacion TEXT NULL,
                km_ingreso TEXT NULL, horas_ingreso TEXT NULL, km_salida TEXT NULL, horas_salida TEXT NULL,
                diagnostico TEXT NULL, trabajo_realizado TEXT NULL, observaciones TEXT NULL,
                costo_mano_obra TEXT, costo_repuestos TEXT, otros_costos TEXT, costo_total TEXT,
                costo_sin_monto_motivo TEXT NULL, moneda_original TEXT, importe_original TEXT,
                tipo_cambio_ars TEXT, fecha_tipo_cambio TEXT NULL, origen_tipo_cambio TEXT NULL, importe_ars TEXT
            )'
        );
        $this->database->query(
            'CREATE TABLE equipos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, codigo TEXT, patente TEXT NULL,
                chasis TEXT NULL, km_actual TEXT, horas_actuales TEXT
            )'
        );
        $this->database->query('CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query(
            'CREATE TABLE orden_tareas (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, orden_id INTEGER, descripcion_solicitada TEXT,
                trabajo_realizado TEXT NULL, estado TEXT, obligatoria INTEGER, orden INTEGER, observaciones TEXT NULL
            )'
        );
        // DECIMAL declarado TEXT en SQLite para replicar lo que devuelve MySQL (cadena con escala).
        $this->database->query(
            'CREATE TABLE orden_costos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, orden_id INTEGER, concepto_id INTEGER NULL,
                categoria TEXT, nombre TEXT, cantidad TEXT, importe_unitario TEXT, importe TEXT,
                origen_precio TEXT, created_at TEXT NULL, created_by INTEGER NULL
            )'
        );

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'nombre' => 'TSA', 'estado' => 1],
            ['id' => 8, 'nombre' => 'Otra', 'estado' => 1],
        ]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'codigo' => 'OB', 'nombre' => 'Oberá', 'estado' => 1],
            ['id' => 2, 'empresa_id' => 7, 'codigo' => 'EN', 'nombre' => 'Encarnación', 'estado' => 1],
            ['id' => 9, 'empresa_id' => 8, 'codigo' => 'PO', 'nombre' => 'Posadas', 'estado' => 1],
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'empresa_id' => 7, 'nombre' => 'Operador', 'email' => 'operador@example.test', 'activo' => 1],
            ['id' => 13, 'empresa_id' => 8, 'nombre' => 'Ajeno', 'email' => 'ajeno@example.test', 'activo' => 1],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador'],
            ['id' => 2, 'nombre' => 'Consulta'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'ordenes.ver'],
            ['id' => 2, 'clave' => 'viajes.ver'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 13, 'rol_id' => 2],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 2, 'permiso_id' => 2],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 1],
            ['usuario_id' => 13, 'sucursal_id' => 9],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'sucursal_id' => 1, 'codigo' => 'CAM-01', 'patente' => 'AB123CD', 'chasis' => 'CH1', 'km_actual' => '1000', 'horas_actuales' => '500'],
            ['id' => 11, 'empresa_id' => 7, 'sucursal_id' => 2, 'codigo' => 'CAM-02', 'patente' => 'EF456GH', 'chasis' => 'CH2', 'km_actual' => '2000', 'horas_actuales' => '600'],
            ['id' => 20, 'empresa_id' => 8, 'sucursal_id' => 9, 'codigo' => 'AJENO-01', 'patente' => 'OT999OT', 'chasis' => 'CH3', 'km_actual' => '0', 'horas_actuales' => '0'],
        ]);
        $this->database->table('tipos_servicio')->insert(['id' => 1, 'nombre' => 'Service mayor']);

        $this->database->table('ordenes_trabajo')->insertBatch([
            $this->order(301, 'OT-0301', 7, 1, 10, 12, '2026-08-30 09:00:00'),
            $this->order(302, 'OT-0302', 7, 1, 10, 12, '2026-08-31 09:00:00'),
            $this->order(303, 'OT-0303', 7, 2, 11, 12, '2026-08-29 09:00:00'),
            $this->order(304, 'OT-0304', 8, 9, 20, 13, '2026-08-28 09:00:00'),
        ]);

        $this->database->table('orden_costos')->insertBatch([
            ['id' => 401, 'empresa_id' => 7, 'orden_id' => 301, 'concepto_id' => 1, 'categoria' => 'MANO_OBRA', 'nombre' => 'Mano de obra mecánica', 'cantidad' => '2.500', 'importe_unitario' => '10000.0000', 'importe' => '25000.00', 'origen_precio' => 'LISTA', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 12],
            ['id' => 402, 'empresa_id' => 7, 'orden_id' => 301, 'concepto_id' => 2, 'categoria' => 'REPUESTO', 'nombre' => 'Filtro de aceite', 'cantidad' => '1.000', 'importe_unitario' => '4500.5000', 'importe' => '4500.50', 'origen_precio' => 'AJUSTADO', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 12],
            // Dato sucio: misma orden_id de la empresa 7 pero con empresa_id 8.
            ['id' => 403, 'empresa_id' => 8, 'orden_id' => 301, 'concepto_id' => null, 'categoria' => 'OTRO', 'nombre' => 'Concepto ajeno', 'cantidad' => '1.000', 'importe_unitario' => '999.0000', 'importe' => '999.00', 'origen_precio' => 'INFORMADO', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 13],
            ['id' => 404, 'empresa_id' => 7, 'orden_id' => 303, 'concepto_id' => 1, 'categoria' => 'MANO_OBRA', 'nombre' => 'Otra sucursal', 'cantidad' => '1.000', 'importe_unitario' => '100.0000', 'importe' => '100.00', 'origen_precio' => 'INFORMADO', 'created_at' => '2026-08-29 10:00:00', 'created_by' => 12],
            ['id' => 405, 'empresa_id' => 8, 'orden_id' => 304, 'concepto_id' => 1, 'categoria' => 'OTRO', 'nombre' => 'Otra empresa', 'cantidad' => '1.000', 'importe_unitario' => '200.0000', 'importe' => '200.00', 'origen_precio' => 'INFORMADO', 'created_at' => '2026-08-28 10:00:00', 'created_by' => 13],
        ]);
    }

    /** @return array<string,mixed> */
    private function order(int $id, string $numero, int $empresaId, int $sucursalId, int $equipoId, int $responsableId, string $apertura): array
    {
        return [
            'id' => $id,
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'equipo_id' => $equipoId,
            'numero' => $numero,
            'origen' => 'PREVENTIVO',
            'prioridad' => 'MEDIA',
            'estado' => 'FINALIZADA',
            'responsable_usuario_id' => $responsableId,
            'tipo_servicio_id' => 1,
            'fecha_apertura' => $apertura,
            'fecha_inicio' => null,
            'fecha_finalizacion' => $apertura,
            'km_ingreso' => '1000',
            'horas_ingreso' => '500',
            'km_salida' => '1050',
            'horas_salida' => '505',
            'diagnostico' => null,
            'trabajo_realizado' => 'Service completo',
            'observaciones' => null,
            'costo_mano_obra' => '25000.00',
            'costo_repuestos' => '4500.50',
            'otros_costos' => '0.00',
            'costo_total' => '29500.50',
            'moneda_original' => 'ARS',
            'importe_original' => '29500.50',
            'tipo_cambio_ars' => '1.00',
            'fecha_tipo_cambio' => null,
            'origen_tipo_cambio' => null,
            'importe_ars' => '29500.50',
        ];
    }

    private function dropTables(): void
    {
        $tables = [
            'orden_costos', 'orden_tareas', 'ordenes_trabajo', 'equipos', 'tipos_servicio',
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
 * Renderer que conserva el payload que el controlador entrega a la vista `app`.
 * La vista real no puede renderizarse en la suite con el layout plano.
 */
final class WorkOrderCostLinesCapturingRenderer implements RendererInterface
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
