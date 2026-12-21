<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\AssignNeumaticOnTruck;
use App\Application\Neumaticos\GetNeumaticAssembly;
use App\Application\Neumaticos\MountNeumatic;
use App\Application\Neumaticos\Port\NeumaticClock;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Application\Neumaticos\SaveNeumaticAxleConfiguration;
use App\Database\Migrations\CreateNeumaticoArmadoEjes;
use App\Database\Migrations\CreateNeumaticoColocaciones;
use App\Database\Migrations\CreateNeumaticosTables;
use App\Infrastructure\Assets\CodeIgniterEquipmentFleetLookup;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticAssemblyReadModel;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticAxleConfigurationRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticBranchScope;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticDepositRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork;
use CodeIgniter\Security\Exceptions\SecurityException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;
use Tests\Support\Neumaticos\NeumaticSchema;

/**
 * Armado del camión por HTTP: rutas GET/POST, permisos por verbo y CSRF,
 * payload que recibe la página Vue y flujos reales de configurar ejes y
 * asignar un neumático sobre la base de test.
 */
final class NeumaticAssemblyHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private \CodeIgniter\Database\BaseConnection $database;
    private string $originalPrefix = '';
    private AssemblyPayloadCapturingRenderer $renderer;
    /** @var list<array<string, mixed>> */
    private array $readings = [];

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El flujo HTTP del armado de neumáticos requiere sqlite3.');
        }
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');

        $this->buildIdentitySchema();
        $this->buildNeumaticSchema();
        $this->injectAssemblyServices();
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

    public function testServicesAreWiredByTheCompositionRoot(): void
    {
        self::assertInstanceOf(GetNeumaticAssembly::class, \Config\Services::getNeumaticAssembly(false));
        self::assertInstanceOf(SaveNeumaticAxleConfiguration::class, \Config\Services::saveNeumaticAxleConfiguration(false));
        self::assertInstanceOf(AssignNeumaticOnTruck::class, \Config\Services::assignNeumaticOnTruck(false));
    }

    public function testAnonymousCannotOpenTheAssembly(): void
    {
        $this->get('neumaticos/armado')->assertRedirect();
    }

    public function testAUserWithoutTireViewPermissionGets403(): void
    {
        $this->actingAs(14)->get('neumaticos/armado?camion=10')->assertStatus(403);
    }

    public function testAViewerGetsThePayloadWithTruckSemiPositionsAndTireLinks(): void
    {
        $response = $this->actingAs(13)->get('neumaticos/armado?camion=10');

        $response->assertStatus(200);
        $shell = $this->renderer->data['appPayload'];
        self::assertSame('tire-assembly', $shell['page']);
        self::assertContains('tire-assembly', array_column($shell['navigation'], 'key'));
        $data = $shell['data'];
        self::assertSame(base_url('neumaticos/armado'), $data['urls']['index']);
        self::assertSame(base_url('neumaticos/armado/asignar'), $data['urls']['assign']);
        self::assertSame(base_url('neumaticos/armado/configuracion'), $data['urls']['configure']);
        self::assertSame(base_url('neumaticos'), $data['urls']['registry']);
        self::assertNotEmpty($data['csrf']['name']);
        self::assertSame('10', $data['oldInput']['camion_id']);
        self::assertSame(10, $data['selectedTractorId']);
        self::assertFalse($data['canOperate']);
        self::assertSame([10], array_column($data['camiones'], 'id'));
        self::assertSame([10, 11], array_column($data['unidades'], 'id'));

        $truck = $data['unidades'][0];
        self::assertTrue($truck['controlsKm']);
        self::assertTrue($truck['canRegisterReading']);
        self::assertFalse($truck['readingFromTractor']);
        self::assertSame(125_000, $truck['readingKm']);
        self::assertFalse($truck['configured']);
        self::assertSame([1 => 'SIMPLE', 2 => 'DOBLE', 3 => 'DOBLE'], $truck['layout']);
        $occupied = $this->position($truck['positions'], 1, 'I', 'S');
        self::assertTrue($occupied['occupied']);
        self::assertSame('TSA 101', $occupied['tire']['number']);
        self::assertSame(base_url('neumaticos/101'), $occupied['tire']['url']);
        $free = $this->position($truck['positions'], 1, 'D', 'S');
        self::assertFalse($free['occupied']);
        self::assertSame(['TSA 100', 'TSA 102'], array_column($data['disponibles'], 'number'));

        $semi = $data['unidades'][1];
        self::assertTrue($semi['isTrailer']);
        self::assertSame('SEM11 · S11', $semi['label']);
        self::assertFalse($semi['controlsKm'], 'el tipo Semirremolque del esquema no controla km, como en la realidad');
        self::assertTrue($semi['canRegisterReading']);
        self::assertTrue($semi['readingFromTractor']);
        self::assertSame(125_000, $semi['readingKm'], 'el km de lectura es el actual del camión');
        self::assertNull($semi['kmActual']);
        self::assertSame([1 => 'DOBLE', 2 => 'DOBLE', 3 => 'DOBLE'], $semi['layout']);
    }

    public function testGettingAForeignTruckRedirectsWithAHumanErrorAndNoData(): void
    {
        $response = $this->actingAs(13)->get('neumaticos/armado?camion=20');

        $response->assertRedirectTo(base_url('neumaticos/armado'));
        self::assertSame(
            'El camión no existe, no está activo o no está autorizado.',
            (string) session()->getFlashdata('error'),
        );
    }

    public function testAssigningWithoutCsrfIsRejected(): void
    {
        $this->expectException(SecurityException::class);

        $this->actingAs(12)->post('neumaticos/armado/asignar', [
            'camion_id' => '10', 'equipo_id' => '10', 'neumatico_id' => '100',
            'eje' => '1', 'lado' => 'D', 'lugar' => 'S', 'km' => '126000',
        ]);
    }

    public function testConfiguringWithoutCsrfIsRejected(): void
    {
        $this->expectException(SecurityException::class);

        $this->actingAs(12)->post('neumaticos/armado/configuracion', [
            'camion_id' => '10', 'equipo_id' => '10', 'cantidad_ejes' => '2',
            'tipo_eje_1' => 'SIMPLE', 'tipo_eje_2' => 'DOBLE',
        ]);
    }

    public function testAViewerCannotAssignAndNothingChanges(): void
    {
        $response = $this->actingAs(13)->post('neumaticos/armado/asignar', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'neumatico_id' => '100',
            'eje' => '1', 'lado' => 'D', 'lugar' => 'S', 'km' => '126000',
        ]));

        $response->assertStatus(403);
        self::assertSame(0, $this->database->table('neumatico_colocaciones')->where('neumatico_id', 100)->countAllResults());
        self::assertSame([], $this->readings);
    }

    public function testAViewerCannotConfigureAxlesAndNothingChanges(): void
    {
        $response = $this->actingAs(13)->post('neumaticos/armado/configuracion', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'cantidad_ejes' => '2',
            'tipo_eje_1' => 'SIMPLE', 'tipo_eje_2' => 'DOBLE',
        ]));

        $response->assertStatus(403);
        self::assertSame(0, $this->database->table('neumatico_armado_ejes')->countAllResults());
    }

    public function testAnOperatorAssignsATireToAFreePositionAndSeesTheSuccessMessage(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/asignar', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'neumatico_id' => '100',
            'eje' => '1', 'lado' => 'D', 'lugar' => 'S', 'km' => '126000',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'Quedó colocado en AB123CD · M10, Eje 1 · derecho · simple.',
            (string) session()->getFlashdata('success'),
        );

        $placement = $this->database->table('neumatico_colocaciones')
            ->where(['empresa_id' => 7, 'neumatico_id' => 100, 'activa' => 1])->get()->getRowArray();
        self::assertSame(10, (int) $placement['equipo_id']);
        self::assertSame('1', (string) $placement['lugar']);
        self::assertSame('D', $placement['lado']);
        self::assertSame('S', $placement['posicion']);
        self::assertSame(126_000, (int) $placement['km_colocacion']);
        self::assertSame('2026-12-21 10:00:00', $placement['fecha_colocacion']);
        self::assertCount(1, $this->readings);
        self::assertSame(10, $this->readings[0]['equipment']);
        self::assertSame(126_000, $this->readings[0]['km']);
    }

    public function testAnOperatorAssignsATireToASemiWithoutKmControlAndTheReadingGoesToTheTruck(): void
    {
        // El semi usa la configuración sugerida (3 ejes dobles); eje 1 izquierdo exterior está libre.
        $response = $this->actingAs(12)->post('neumaticos/armado/asignar', $this->form([
            'camion_id' => '10', 'equipo_id' => '11', 'neumatico_id' => '102',
            'eje' => '1', 'lado' => 'I', 'lugar' => 'E', 'km' => '126000',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'Quedó colocado en SEM11 · S11, Eje 1 · izquierdo · exterior.',
            (string) session()->getFlashdata('success'),
        );

        $placement = $this->database->table('neumatico_colocaciones')
            ->where(['empresa_id' => 7, 'neumatico_id' => 102, 'activa' => 1])->get()->getRowArray();
        self::assertSame(11, (int) $placement['equipo_id'], 'la colocación queda en el semi');
        self::assertSame('1', (string) $placement['lugar']);
        self::assertSame('I', $placement['lado']);
        self::assertSame('E', $placement['posicion']);
        self::assertSame(126_000, (int) $placement['km_colocacion']);

        self::assertCount(1, $this->readings);
        self::assertSame(10, $this->readings[0]['equipment'], 'la lectura se registra en el camión, no en el semi');
        self::assertSame(126_000, $this->readings[0]['km']);
        self::assertSame(
            'Neumático TSA 102 colocado: Eje 1 · izquierdo · exterior',
            $this->readings[0]['reference'],
        );
    }

    public function testAssigningToAPositionOutsideTheConfigurationRedirectsWithTheDomainMessage(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/asignar', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'neumatico_id' => '102',
            'eje' => '1', 'lado' => 'I', 'lugar' => 'E', 'km' => '126000',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'La posición no pertenece a la configuración de ejes del equipo.',
            (string) session()->getFlashdata('error'),
        );
        self::assertSame(0, $this->database->table('neumatico_colocaciones')->where('neumatico_id', 102)->countAllResults());
        self::assertSame([], $this->readings);
    }

    public function testAssigningWithoutKilometersIsRejectedBeforeCallingTheUseCase(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/asignar', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'neumatico_id' => '100',
            'eje' => '1', 'lado' => 'D', 'lugar' => 'S',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'Indicá los km de la unidad para asignar el neumático.',
            (string) session()->getFlashdata('error'),
        );
        self::assertSame(0, $this->database->table('neumatico_colocaciones')->where('neumatico_id', 100)->countAllResults());
        self::assertSame([], $this->readings);
    }

    public function testAnOperatorSavesTheAxleConfiguration(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/configuracion', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'cantidad_ejes' => '2',
            'tipo_eje_1' => 'SIMPLE', 'tipo_eje_2' => 'DOBLE',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'La configuración de 2 ejes de AB123CD · M10 quedó guardada.',
            (string) session()->getFlashdata('success'),
        );
        $rows = $this->database->table('neumatico_armado_ejes')
            ->where('empresa_id', 7)->where('equipo_id', 10)->orderBy('eje')->get()->getResultArray();
        self::assertSame(['SIMPLE', 'DOBLE'], array_column($rows, 'tipo'));
        self::assertSame([12, 12], array_map('intval', array_column($rows, 'created_by')));
    }

    public function testSavingAConfigurationThatLeavesAnOccupiedPositionOutsideIsRejected(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/configuracion', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'cantidad_ejes' => '2',
            'tipo_eje_1' => 'DOBLE', 'tipo_eje_2' => 'DOBLE',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'No se puede guardar: el neumático TSA 101 está en Eje 1 · izquierdo · simple y quedaría fuera de la configuración.',
            (string) session()->getFlashdata('error'),
        );
        self::assertSame(0, $this->database->table('neumatico_armado_ejes')->countAllResults());
        self::assertSame(1, $this->database->table('neumatico_colocaciones')->where('activa', 1)->countAllResults());
    }

    public function testInvalidAxleCountIsRejectedWithTheDomainMessage(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/armado/configuracion', $this->form([
            'camion_id' => '10', 'equipo_id' => '10', 'cantidad_ejes' => '0',
        ]));

        $response->assertRedirectTo(base_url('neumaticos/armado') . '?camion=10');
        self::assertSame(
            'La configuración de ejes necesita al menos un eje.',
            (string) session()->getFlashdata('error'),
        );
        self::assertSame(0, $this->database->table('neumatico_armado_ejes')->countAllResults());
    }

    public function testEveryRouteDeclaresItsPermission(): void
    {
        $routes = (string) file_get_contents(APPPATH . 'Config/Routes.php');

        self::assertMatchesRegularExpression("#group\\('neumaticos/armado', \\['filter' => \\['auth'\\]\\]#", $routes);
        self::assertMatchesRegularExpression("#->get\\('', 'NeumaticAssembly::index', \\['filter' => 'permission:neumaticos\\.ver'\\]#", $routes);
        self::assertMatchesRegularExpression("#->post\\('asignar', 'NeumaticAssembly::assign', \\['filter' => 'permission:neumaticos\\.operar'\\]#", $routes);
        self::assertMatchesRegularExpression("#->post\\('configuracion', 'NeumaticAssembly::configure', \\['filter' => 'permission:neumaticos\\.operar'\\]#", $routes);
    }

    private function injectAssemblyServices(): void
    {
        $catalog = new CodeIgniterEquipmentFleetLookup($this->database);
        $read = new CodeIgniterNeumaticAssemblyReadModel($this->database);
        $configurations = new CodeIgniterNeumaticAxleConfigurationRepository($this->database);
        $unitOfWork = new CodeIgniterNeumaticsUnitOfWork($this->database);

        Services::injectMock('getNeumaticAssembly', new GetNeumaticAssembly(
            $read,
            $configurations,
            $catalog,
            new CodeIgniterNeumaticBranchScope($this->database),
        ));
        Services::injectMock('saveNeumaticAxleConfiguration', new SaveNeumaticAxleConfiguration(
            $catalog,
            $read,
            $configurations,
            $unitOfWork,
        ));

        $clock = new class implements NeumaticClock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-21 10:00:00');
            }
        };
        $recorder = new class ($this) implements NeumaticReadingRecorder {
            public function __construct(private readonly NeumaticAssemblyHttpTest $test)
            {
            }

            public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
            {
                $this->test->recordReading($actor, $equipmentId, $at, $kilometers, $reference);
            }
        };
        $mount = new MountNeumatic(
            new CodeIgniterNeumaticRepository($this->database),
            new CodeIgniterNeumaticDepositRepository($this->database),
            $catalog,
            $recorder,
            $unitOfWork,
            $clock,
        );
        Services::injectMock('assignNeumaticOnTruck', new AssignNeumaticOnTruck($catalog, $configurations, $mount));

        $this->renderer = new AssemblyPayloadCapturingRenderer();
        Services::injectMock('renderer', $this->renderer);
    }

    public function recordReading(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        $this->readings[] = [
            'equipment' => $equipmentId,
            'at' => $at->format('Y-m-d H:i:s'),
            'km' => $kilometers,
            'reference' => $reference,
            'user' => $actor->userId(),
        ];
    }

    /** @param array<string, string> $fields @return array<string, string> */
    private function form(array $fields): array
    {
        return $fields + [csrf_token() => csrf_hash()];
    }

    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    /** @param list<array<string, mixed>> $positions @return array<string, mixed> */
    private function position(array $positions, int $axle, string $side, string $slot): array
    {
        foreach ($positions as $position) {
            if ($position['eje'] === $axle && $position['lado'] === $side && $position['lugar'] === $slot) {
                return $position;
            }
        }

        self::fail(sprintf('No estaba la posición %d %s %s.', $axle, $side, $slot));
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

        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'nombre' => 'TSA', 'estado' => 1],
            ['id' => 8, 'nombre' => 'Otra', 'estado' => 1],
        ]);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'codigo' => 'OB', 'nombre' => 'Oberá', 'estado' => 1],
            ['id' => 9, 'empresa_id' => 8, 'codigo' => 'PO', 'nombre' => 'Posadas', 'estado' => 1],
        ]);
        $this->database->table('usuarios')->insertBatch([
            ['id' => 12, 'empresa_id' => 7, 'nombre' => 'Operador', 'email' => 'operador@example.test', 'activo' => 1],
            ['id' => 13, 'empresa_id' => 7, 'nombre' => 'Consulta', 'email' => 'consulta@example.test', 'activo' => 1],
            ['id' => 14, 'empresa_id' => 7, 'nombre' => 'Sin permisos', 'email' => 'sin@example.test', 'activo' => 1],
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador'],
            ['id' => 2, 'nombre' => 'Consulta'],
            ['id' => 3, 'nombre' => 'SinPermisos'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'neumaticos.operar'],
            ['id' => 2, 'clave' => 'neumaticos.ver'],
        ]);
        $this->database->table('usuario_roles')->insertBatch([
            ['usuario_id' => 12, 'rol_id' => 1],
            ['usuario_id' => 13, 'rol_id' => 2],
            ['usuario_id' => 14, 'rol_id' => 3],
        ]);
        $this->database->table('rol_permisos')->insertBatch([
            ['rol_id' => 1, 'permiso_id' => 1],
            ['rol_id' => 1, 'permiso_id' => 2],
            ['rol_id' => 2, 'permiso_id' => 2],
        ]);
        $this->database->table('usuario_sucursales')->insertBatch([
            ['usuario_id' => 12, 'sucursal_id' => 1],
            ['usuario_id' => 13, 'sucursal_id' => 1],
            ['usuario_id' => 14, 'sucursal_id' => 1],
        ]);
    }

    private function buildNeumaticSchema(): void
    {
        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL, controla_km TINYINT NOT NULL DEFAULT 0)');
        $this->database->query(
            'CREATE TABLE equipos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'tipo_equipo_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, '
            . "km_actual BIGINT NULL, estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVO', deleted_at DATETIME NULL, "
            . 'UNIQUE (empresa_id, id))'
        );
        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'nombre' => 'Tractor', 'controla_km' => 1],
            ['id' => 2, 'nombre' => 'Semirremolque', 'controla_km' => 0],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 1, 'codigo' => 'M10', 'patente' => 'AB123CD', 'km_actual' => 125_000, 'estado' => 'ACTIVO'],
            ['id' => 11, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 2, 'codigo' => 'S11', 'patente' => 'SEM11', 'km_actual' => null, 'estado' => 'ACTIVO'],
            ['id' => 20, 'empresa_id' => 8, 'sucursal_id' => 9, 'tipo_equipo_id' => 1, 'codigo' => 'M20', 'patente' => 'XX999XX', 'km_actual' => 10_000, 'estado' => 'ACTIVO'],
        ]);

        (new CreateNeumaticosTables(Database::forge($this->database)))->up();
        NeumaticSchema::installMountings($this->database);
        NeumaticSchema::installEquipmentRelations($this->database);
        NeumaticSchema::installAxleConfiguration($this->database);

        $this->database->table('equipo_relaciones')->insert([
            'id' => 1, 'empresa_id' => 7, 'equipo_principal_id' => 10, 'equipo_relacionado_id' => 11,
            'tipo_relacion' => 'TRACTOR_ACOPLADO', 'desde' => '2026-11-01 00:00:00', 'hasta' => null,
            'usuario_id' => 12, 'finalizado_por' => null, 'observaciones' => null, 'observaciones_fin' => null,
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $this->database->table('neumaticos')->insertBatch([
            ['id' => 100, 'empresa_id' => 7, 'sucursal_id' => 1, 'numero' => 'TSA 100', 'estado' => 'NUEVA', 'created_by' => 12],
            ['id' => 101, 'empresa_id' => 7, 'sucursal_id' => 1, 'numero' => 'TSA 101', 'estado' => 'MEDIO_USO', 'created_by' => 12],
            ['id' => 102, 'empresa_id' => 7, 'sucursal_id' => 1, 'numero' => 'TSA 102', 'estado' => 'REPARADO', 'created_by' => 12],
        ]);
        $this->database->table('neumatico_colocaciones')->insert([
            'empresa_id' => 7, 'neumatico_id' => 101, 'equipo_id' => 10, 'lugar' => '1', 'lado' => 'I',
            'posicion' => 'S', 'boton' => null, 'fecha_colocacion' => '2026-12-01 08:00:00',
            'km_colocacion' => 120_000, 'fecha_extraccion' => null, 'km_extraccion' => null,
            'activa' => 1, 'created_by' => 12,
        ]);
    }

    private function dropTables(): void
    {
        $tables = [
            'neumatico_armado_ejes', 'equipo_relaciones', 'neumatico_colocaciones',
            'neumatico_estado_historial', 'neumaticos', 'neumaticos_estados',
            'neumatico_tipos_cubierta', 'neumatico_modelos', 'neumatico_marcas',
            'deposito_movimientos', 'deposito_stock', 'depositos', 'equipos', 'tipos_equipo',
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
 * Renderer que conserva los datos que el controlador entrega a la vista, ya que
 * el layout plano no tiene `public/` para el bundle de Vite.
 */
final class AssemblyPayloadCapturingRenderer implements RendererInterface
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
        $this->data[$name] = $value;

        return $this;
    }

    public function resetData(): self
    {
        $this->data = [];

        return $this;
    }
}
