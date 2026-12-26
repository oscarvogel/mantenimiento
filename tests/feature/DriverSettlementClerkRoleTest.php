<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetOperationalTrip;
use App\Application\Trips\GetTripCompanyResult;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\Port\OperationalTripReadModel;
use App\Database\Migrations\AddDriverSettlementClerkRole;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;

require_once APPPATH . 'Database/Migrations/2026-12-26-150000_AddDriverSettlementClerkRole.php';

/** Rol «Liquidador de choferes»: qué crea la migración y qué puede hacer. */
final class DriverSettlementClerkRoleTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const TABLES = ['usuario_sucursales', 'rol_permisos', 'usuario_roles', 'permisos', 'roles', 'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas'];

    private BaseConnection $database;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();
        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->buildSchema();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->database->resetDataCache();
        $this->database->setPrefix($this->originalPrefix);
        parent::tearDown();
    }

    public function testMigrationCreatesTheRoleOnceWithOnlyItsThreePermissions(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        self::assertSame(1, $this->database->table('roles')->where('nombre', 'Liquidador de choferes')->countAllResults());
        self::assertSame(['viajes.liquidacion_chofer.ver', 'viajes.liquidar', 'viajes.ver'], $this->rolePermissions());
        // Los demás roles quedan como estaban.
        self::assertSame(1, $this->database->table('rol_permisos')->where('rol_id', 1)->countAllResults());
    }

    public function testMigrationDoesNotLeaveAHalfRoleWhenAPermissionIsMissing(): void
    {
        $this->database->table('permisos')->where('clave', 'viajes.liquidar')->delete();

        try {
            $this->migration()->up();
            self::fail('Sin el permiso de liquidar no debe crear el rol.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('viajes.liquidar', $exception->getMessage());
        }
        self::assertSame(0, $this->database->table('roles')->where('nombre', AddDriverSettlementClerkRole::ROLE)->countAllResults());
    }

    public function testDownRemovesTheRoleOnlyWhileNobodyUsesIt(): void
    {
        $this->migration()->up();
        $this->assignRole();
        $this->migration()->down();
        self::assertCount(3, $this->rolePermissions());

        $this->database->table('usuario_roles')->where('usuario_id', 12)->delete();
        $this->migration()->down();
        self::assertSame([], $this->rolePermissions());
        self::assertSame(0, $this->database->table('roles')->where('nombre', AddDriverSettlementClerkRole::ROLE)->countAllResults());
        self::assertSame(5, $this->database->table('permisos')->countAllResults());
    }

    public function testSeederGivesTheSameRoleToNewInstallations(): void
    {
        $seeder = (string) file_get_contents(APPPATH . 'Database/Seeds/InitialSeeder.php');
        $list = "['" . implode("', '", AddDriverSettlementClerkRole::PERMISSIONS) . "']";

        self::assertStringContainsString("'Liquidador de choferes' => " . $list, $seeder);
        self::assertStringContainsString("'Liquidador de choferes' => '" . AddDriverSettlementClerkRole::DESCRIPTION . "'", $seeder);
    }

    /** De todas las rutas de escritura protegidas por permiso, solo alcanza las dos del pago. */
    public function testTheOnlyWritesTheRoleReachesAreTheSettlementPayments(): void
    {
        $routes = service('routes');
        $routes->loadRoutes();
        $reached = [];
        $checked = 0;
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach (array_keys($routes->getRoutes($verb, false)) as $route) {
                foreach ((array) ($routes->getRoutesOptions($route, $verb)['filter'] ?? []) as $filter) {
                    if (! str_starts_with((string) $filter, 'permission:')) {
                        continue;
                    }
                    $checked++;
                    if (array_intersect(explode(',', substr((string) $filter, 11)), AddDriverSettlementClerkRole::PERMISSIONS) !== []) {
                        $reached[] = $route;
                    }
                }
            }
        }
        sort($reached);

        self::assertGreaterThan(50, $checked);
        self::assertSame([
            'viajes/operativos/([0-9]+)/liquidacion/pagar',
            'viajes/operativos/([0-9]+)/liquidacion/revertir',
        ], $reached);
    }

    public function testAUserWithTheRoleIsDeniedEditingCancellingAndCompanyData(): void
    {
        $this->migration()->up();
        $this->assignRole();

        foreach (['viajes/operativos/55', 'viajes/operativos/55/cancelar', 'viajes/operativos/55/tramos', 'viajes/operativos/55/cerrar', 'viajes/operativos/55/tramos/9/flete-facturacion'] as $path) {
            $this->withSession(['usuario_id' => 12]);
            $this->post($path, [csrf_token() => csrf_hash()])->assertStatus(403);
        }
        foreach (['viajes/rentabilidad', 'viajes/operativos/55/resultado-empresa', 'viajes/operativos/55/resumen.pdf', 'clientes/cuenta-corriente', 'viajes/operativos/nuevo'] as $path) {
            $this->withSession(['usuario_id' => 12]);
            $this->get($path)->assertStatus(403);
        }
    }

    public function testTheTripScreenOffersOnlyTheSettlementActions(): void
    {
        $actor = new ActorContext(12, 7, false, false, [AddDriverSettlementClerkRole::ROLE], AddDriverSettlementClerkRole::PERMISSIONS, [10]);
        foreach (['PLANIFICADO', 'EN_CURSO', 'FINALIZADO'] as $status) {
            $detail = (new GetOperationalTrip(new ClerkRoleTripReadModel($status)))->execute($actor, 55);
            foreach (['canOperate', 'canRegisterCosts', 'canImportFuel', 'canEdit', 'canStart', 'canCancel', 'canClose', 'canAddLegs', 'canCancelLegs', 'canCorrectLegs', 'canCompleteFuelPrices', 'canCreateConcepts', 'canCreateExpenseCategories', 'canViewCompanyResult'] as $flag) {
                self::assertFalse($detail[$flag], $flag . ' en ' . $status);
            }
            self::assertTrue($detail['canViewDriverSettlement']);
            self::assertSame($status === 'FINALIZADO', $detail['canMarkSettlementPaid']);
        }
        self::assertFalse(GetTripCompanyResult::canView($actor));
    }

    private function migration(): AddDriverSettlementClerkRole
    {
        return new AddDriverSettlementClerkRole(Database::forge($this->database));
    }

    /** @return list<string> */
    private function rolePermissions(): array
    {
        return array_column($this->database->table('rol_permisos rp')->select('p.clave')
            ->join('permisos p', 'p.id = rp.permiso_id')->join('roles r', 'r.id = rp.rol_id')
            ->where('r.nombre', 'Liquidador de choferes')->orderBy('p.clave')->get()->getResultArray(), 'clave');
    }

    private function assignRole(): void
    {
        $role = $this->database->table('roles')->where('nombre', AddDriverSettlementClerkRole::ROLE)->get()->getRowArray();
        $this->database->table('usuario_roles')->insert(['usuario_id' => 12, 'rol_id' => $role['id']]);
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $table) {
            $this->database->query('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private function buildSchema(): void
    {
        $this->dropTables();
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT NULL, nombre_fantasia TEXT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE empresa_configuracion_presentacion (empresa_id INTEGER NOT NULL, frontend_profile VARCHAR(50) NULL)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, codigo VARCHAR(20) NULL, nombre TEXT NOT NULL, estado INTEGER NOT NULL DEFAULT 1, deleted_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, empresa_id INTEGER NULL, nombre TEXT NOT NULL, email TEXT NULL, password_hash TEXT NULL, es_superadmin INTEGER NOT NULL DEFAULT 0, activo INTEGER NOT NULL DEFAULT 1, ultimo_acceso DATETIME NULL, deleted_at DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL UNIQUE, descripcion TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY, clave TEXT NOT NULL UNIQUE, descripcion TEXT NULL, created_at DATETIME NULL, updated_at DATETIME NULL)');
        $this->database->query('CREATE TABLE usuario_roles (usuario_id INTEGER NOT NULL, rol_id INTEGER NOT NULL, created_at DATETIME NULL, PRIMARY KEY (usuario_id, rol_id))');
        $this->database->query('CREATE TABLE rol_permisos (rol_id INTEGER NOT NULL, permiso_id INTEGER NOT NULL, created_at DATETIME NULL, PRIMARY KEY (rol_id, permiso_id))');
        $this->database->query('CREATE TABLE usuario_sucursales (usuario_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL)');

        $this->database->table('empresas')->insert(['id' => 7, 'razon_social' => 'Empresa S.A.', 'nombre_fantasia' => 'Empresa']);
        $this->database->table('sucursales')->insert(['id' => 10, 'empresa_id' => 7, 'codigo' => 'AR', 'nombre' => 'Argentina']);
        $this->database->table('usuarios')->insert(['id' => 12, 'empresa_id' => 7, 'nombre' => 'Liquidador', 'email' => 'liquidador@example.test']);
        $this->database->table('usuario_sucursales')->insert(['usuario_id' => 12, 'sucursal_id' => 10]);
        $this->database->table('roles')->insert(['id' => 1, 'nombre' => 'Responsable de mantenimiento']);
        foreach (['viajes.ver', 'viajes.operar', 'viajes.economico.ver', 'viajes.liquidacion_chofer.ver', 'viajes.liquidar'] as $i => $key) {
            $this->database->table('permisos')->insert(['id' => $i + 1, 'clave' => $key]);
        }
        $this->database->table('rol_permisos')->insert(['rol_id' => 1, 'permiso_id' => 2]);
    }
}

final class ClerkRoleTripReadModel implements OperationalTripReadModel
{
    public function __construct(private readonly string $status)
    {
    }

    public function find(int $companyId, ?array $branchIds, int $tripId): ?array
    {
        return [
            'trip' => ['id' => $tripId, 'numero' => 42, 'estado' => $this->status],
            'assignments' => [['rol' => 'CHOFER', 'empleado_id' => 3, 'porcentaje_liquidacion' => 14.0]],
            'legs' => [['id' => 1, 'orden' => 1, 'origen' => 'A', 'destino' => 'B', 'flete_facturacion_ars' => 1000.0, 'flete_liquidacion_ars' => 800.0]],
            'stops' => [], 'fuel' => [], 'expenses' => [], 'cashMovements' => [], 'otherEarnings' => [],
        ];
    }

    public function branches(int $companyId, ?array $branchIds): array { return []; }
    public function equipmentOptions(int $companyId, ?array $branchIds): array { return []; }
    public function driverOptions(int $companyId, ?array $branchIds): array { return []; }
    public function list(int $companyId, ?array $branchIds, OperationalTripFilters $filters, int $page, int $perPage): array { return ['items' => [], 'total' => 0]; }
}
