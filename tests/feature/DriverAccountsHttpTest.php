<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetDriverAccount;
use App\Application\Trips\ListDriverAccounts;
use App\Application\Trips\Port\DriverAccountReadModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Services;

final class DriverAccountsHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private \CodeIgniter\Database\BaseConnection $database;
    private string $originalPrefix = '';
    private DriverAccountsPayloadCapturingRenderer $renderer;

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();
        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->buildIdentitySchema();

        $readModel = new DriverAccountsHttpReadModelFake();
        Services::injectMock('listDriverAccounts', new ListDriverAccounts($readModel));
        Services::injectMock('getDriverAccount', new GetDriverAccount($readModel));
        Services::injectMock('renderer', $this->renderer = new DriverAccountsPayloadCapturingRenderer());
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach ([
                'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
                'usuarios', 'empresa_configuracion_presentacion', 'sucursales', 'empresas',
            ] as $table) {
                $this->database->query('DROP TABLE IF EXISTS ' . $table);
            }
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }
        parent::tearDown();
    }

    public function testServicesAreWiredAndRoutesRequireThePermission(): void
    {
        self::assertInstanceOf(ListDriverAccounts::class, service('listDriverAccounts'));
        self::assertInstanceOf(GetDriverAccount::class, service('getDriverAccount'));

        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        foreach ([
            "get('viajes/cuentas-choferes'",
            "get('viajes/cuentas-choferes/(:num)'",
        ] as $route) {
            self::assertMatchesRegularExpression(
                '#\$routes->' . preg_quote($route, '#') . ",[^\\n]*'auth', 'permission:viajes\\.liquidacion_chofer\\.ver'#",
                $routes,
                $route,
            );
        }
    }

    public function testAnonymousIsSentToLogin(): void
    {
        $this->get('viajes/cuentas-choferes')->assertRedirect();
        $this->get('viajes/cuentas-choferes/1')->assertRedirect();
    }

    public function testViewerWithPermissionSeesListWithFilters(): void
    {
        $response = $this->actingAs(12)->get('viajes/cuentas-choferes?q=Ana&saldo=le_debemos&pagina=1');
        $response->assertStatus(200);

        $payload = $this->payload();
        self::assertSame('driver-accounts', $payload['page']);
        self::assertSame('Ana', $payload['data']['search']);
        self::assertSame('le_debemos', $payload['data']['balance']);
        self::assertCount(1, $payload['data']['rows']);
        self::assertSame('Ana Alvarez', $payload['data']['rows'][0]['nombre_completo']);
        self::assertTrue($payload['data']['limited_to_branches']);
        self::assertContains('driver-accounts', array_column($payload['navigation'], 'key'));

        $this->actingAs(12)->get('viajes/cuentas-choferes?saldo=nos_debe')->assertStatus(200);
        $rows = $this->payload()['data']['rows'];
        self::assertCount(1, $rows);
        self::assertSame('Beto Benitez', $rows[0]['nombre_completo']);
    }

    public function testViewerWithPermissionSeesDetailWithDateFilters(): void
    {
        $response = $this->actingAs(12)->get('viajes/cuentas-choferes/1?desde=2026-11-01&hasta=2026-11-30');
        $response->assertStatus(200);

        $payload = $this->payload();
        self::assertSame('driver-account-detail', $payload['page']);
        self::assertSame('Ana Alvarez', $payload['data']['driver']['nombre_completo']);
        self::assertSame('2026-11-01', $payload['data']['filters']['from']);
        self::assertSame('2026-11-30', $payload['data']['filters']['to']);
        self::assertCount(1, $payload['data']['pending_payments']);
        self::assertSame(100.0, $payload['data']['current_balance_ars']);
        self::assertContains('driver-accounts', array_column($payload['navigation'], 'key'));
        $menuItem = array_values(array_filter($payload['navigation'], static fn (array $item): bool => $item['key'] === 'driver-accounts'))[0];
        self::assertTrue($menuItem['active']);
    }

    public function testWithoutPermissionIsRejected(): void
    {
        $this->actingAs(13)->get('viajes/cuentas-choferes')->assertStatus(403);
        $this->actingAs(13)->get('viajes/cuentas-choferes/1')->assertStatus(403);
    }

    public function testPermissionWithoutTripsViewHidesTripAndSettlementLinks(): void
    {
        $this->actingAs(14)->get('viajes/cuentas-choferes/1')->assertStatus(200);
        $data = $this->payload()['data'];
        self::assertArrayNotHasKey('settlement_url', $data['pending_payments'][0]);
        self::assertArrayNotHasKey('trip_url', $data['movements'][0]);
    }

    public function testForeignDriverIsRejectedWithHumanMessage(): void
    {
        $response = $this->actingAs(12)->get('viajes/cuentas-choferes/999');
        $response->assertRedirectTo(base_url('viajes/cuentas-choferes'));
        self::assertSame(
            'El chofer solicitado no existe o no está autorizado.',
            (string) session()->getFlashdata('error'),
        );
    }

    public function testInvalidDateFilterReturnsToListWithError(): void
    {
        $response = $this->actingAs(12)->get('viajes/cuentas-choferes/1?desde=2026-02-30');
        $response->assertRedirectTo(base_url('viajes/cuentas-choferes'));
        self::assertStringContainsString('no es válida', (string) session()->getFlashdata('error'));
    }

    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    private function payload(): array
    {
        return $this->renderer->data['appPayload'] ?? [];
    }

    private function buildIdentitySchema(): void
    {
        foreach ([
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'empresa_configuracion_presentacion', 'sucursales', 'empresas',
        ] as $table) {
            $this->database->query('DROP TABLE IF EXISTS ' . $table);
        }
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL, nombre_fantasia TEXT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE empresa_configuracion_presentacion (empresa_id INTEGER NOT NULL, frontend_profile VARCHAR(50) NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo VARCHAR(20) NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, nombre TEXT NOT NULL, email TEXT NULL, password_hash TEXT NULL, es_superadmin INTEGER NOT NULL DEFAULT 0, activo INTEGER NOT NULL DEFAULT 1, ultimo_acceso DATETIME NULL, deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, descripcion TEXT NULL)');
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY, clave TEXT NOT NULL UNIQUE, descripcion TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_roles (usuario_id INTEGER NOT NULL, rol_id INTEGER NOT NULL)');
        $this->database->query('CREATE TABLE rol_permisos (rol_id INTEGER NOT NULL, permiso_id INTEGER NOT NULL, created_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_sucursales (usuario_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL)');

        $this->database->table('empresas')->insert(['id' => 7, 'razon_social' => 'TSA S.A.', 'nombre_fantasia' => 'TSA', 'estado' => 1, 'deleted_at' => null]);
        $this->database->table('sucursales')->insert(['id' => 1, 'empresa_id' => 7, 'codigo' => 'OB', 'nombre' => 'Oberá', 'estado' => 1, 'deleted_at' => null]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'empresa_id' => 7, 'nombre' => 'Cuentas choferes', 'email' => 'cuentas@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 7, 'nombre' => 'Sin permiso', 'email' => 'sinpermiso@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 7, 'nombre' => 'Solo liquidación', 'email' => 'liquidacion@example.test', 'activo' => 1, 'es_superadmin' => 0, 'deleted_at' => null],
            ['id' => 15, 'empresa_id' => null, 'nombre' => 'Superadmin', 'email' => 'super@example.test', 'activo' => 1, 'es_superadmin' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador de cuentas'],
            ['id' => 2, 'nombre' => 'Sin permiso'],
            ['id' => 3, 'nombre' => 'Solo liquidación'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'viajes.liquidacion_chofer.ver'],
            ['id' => 2, 'clave' => 'viajes.ver'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 13, 'rol_id' => 2],
            ['usuario_id' => 14, 'rol_id' => 3],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 1, 'permiso_id' => 2],
            ['rol_id' => 3, 'permiso_id' => 1],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 1],
            ['usuario_id' => 13, 'sucursal_id' => 1],
            ['usuario_id' => 14, 'sucursal_id' => 1],
        ]);
    }
}

final class DriverAccountsHttpReadModelFake implements DriverAccountReadModel
{
    public function load(int $companyId, ?array $branchIds): array
    {
        return [
            'company_default_percentage' => null,
            'drivers' => [
                ['id' => 1, 'nombre' => 'Ana', 'apellido' => 'Alvarez', 'documento' => '30000001', 'legajo' => 'L1', 'activo' => true, 'dado_de_baja' => false, 'fecha_baja' => null],
                ['id' => 2, 'nombre' => 'Beto', 'apellido' => 'Benitez', 'documento' => '30000002', 'legajo' => 'L2', 'activo' => true, 'dado_de_baja' => false, 'fecha_baja' => null],
            ],
            'trips' => [
                [
                    'id' => 1, 'numero' => 11, 'estado' => 'FINALIZADO',
                    'fecha_salida_planificada' => '2026-11-01 08:00:00', 'fecha_salida_real' => '2026-11-01 09:00:00',
                    'fecha_regreso_planificada' => '2026-11-05 18:00:00', 'fecha_regreso_real' => '2026-11-05 17:00:00',
                    'drivers' => [['empleado_id' => 1, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Ana Alvarez']],
                    'legs' => [['id' => 1, 'flete_liquidacion_ars' => 1000.0]],
                    'expenses' => [], 'cash_movements' => [], 'other_earnings' => [], 'payment' => null,
                ],
                [
                    'id' => 2, 'numero' => 12, 'estado' => 'FINALIZADO',
                    'fecha_salida_planificada' => '2026-11-02 08:00:00', 'fecha_salida_real' => '2026-11-02 09:00:00',
                    'fecha_regreso_planificada' => '2026-11-06 18:00:00', 'fecha_regreso_real' => '2026-11-06 17:00:00',
                    'drivers' => [['empleado_id' => 2, 'porcentaje_liquidacion' => 10.0, 'master_percentage' => null, 'label' => 'Beto Benitez']],
                    'legs' => [['id' => 2, 'flete_liquidacion_ars' => 1000.0]],
                    'expenses' => [],
                    'cash_movements' => [['tipo' => 'RETIRO', 'importe_ars' => 200.0]],
                    'other_earnings' => [], 'payment' => null,
                ],
            ],
        ];
    }

    public function employeesWithDriverAccount(int $companyId, ?array $branchIds, array $employeeIds): array
    {
        return [];
    }
}

final class DriverAccountsPayloadCapturingRenderer implements RendererInterface
{
    /** @var array<string,mixed> */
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
        $this->data[$name] = $value;

        return $this;
    }

    public function resetData(): self
    {
        $this->data = [];

        return $this;
    }
}
