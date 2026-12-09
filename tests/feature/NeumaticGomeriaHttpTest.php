<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Neumaticos\GomeriaOrderResult;
use App\Application\Neumaticos\LaunchGomeriaOrderCommand;
use App\Application\Neumaticos\NeumaticDetachment;
use App\Application\Neumaticos\Port\GomeriaOrderLauncher;
use App\Application\Neumaticos\Port\NeumaticReadingRecorder;
use App\Application\Neumaticos\SendNeumaticToGomeria;
use App\Database\Migrations\CreateNeumaticoColocaciones;
use App\Database\Migrations\CreateNeumaticosTables;
use App\Domain\Neumaticos\Neumatic;
use App\Domain\Neumaticos\NeumaticNumber;
use App\Domain\Neumaticos\NeumaticPosition;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticRepository;
use App\Infrastructure\Neumaticos\CodeIgniterNeumaticsUnitOfWork;
use App\Infrastructure\Neumaticos\SystemNeumaticClock;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\RendererInterface;
use Config\Database;
use Config\Services;

/**
 * Flujo autenticado de envío a gomería por HTTP.
 *
 * El repo no tenía un harness de sesiones autenticadas en `tests/feature`:
 * todos los tests existentes sólo cubrían el rechazo sin CSRF. Acá se usa lo
 * que ya provee CI4 (`withSession`) y se arma la sesión con las tablas reales
 * de identidad. El caso de uso es el real; sólo se reemplaza el puerto de
 * apertura de OT para no depender del numerador `FOR UPDATE` de MySQL.
 */
final class NeumaticGomeriaHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private \CodeIgniter\Database\BaseConnection $database;
    private RecordingGomeriaLauncher $launcher;
    private int $tireId;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        // El grupo `tests` trae DBPrefix `db_`; el esquema de este test usa
        // los nombres reales de las migraciones, sin prefijo.
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->buildIdentitySchema();
        $this->buildNeumaticSchema();
        $this->buildWorkOrderLinkSchema();

        $this->tireId = $this->registerExtractedTire(7, 1, 10, 'TSA 181917');
        $this->registerExtractedTire(8, 9, 20, 'OTRA 1');

        $this->launcher = new RecordingGomeriaLauncher();
        // El caso de uso es el real; se arma con la conexión del test y sólo se
        // reemplaza el puerto que abre la OT.
        Services::injectMock('sendNeumaticToGomeria', new SendNeumaticToGomeria(
            new CodeIgniterNeumaticRepository($this->database),
            new NeumaticDetachment(new NeverRecordingNeumaticReadings()),
            new CodeIgniterNeumaticsUnitOfWork($this->database),
            new SystemNeumaticClock(),
            $this->launcher,
        ));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            // La conexión `tests` es compartida por toda la suite: dejar el
            // esquema de este test haría fallar a los que crean sus tablas.
            $this->dropTables();
            $this->database->resetDataCache();
            $this->database->setPrefix($this->originalPrefix);
        }

        parent::tearDown();
    }

    public function testAnOperatorSendsTheTireAndGetsTheWorkOrderNumber(): void
    {
        $response = $this->actingAs(12)
            ->post('neumaticos/' . $this->tireId . '/gomeria', $this->form(['motivo' => 'Pinchadura en ruta']));

        $response->assertRedirectTo(base_url('neumaticos/' . $this->tireId));
        self::assertStringContainsString('2026-000123', (string) session()->getFlashdata('success'));
        self::assertStringContainsString('quedó en reparación', (string) session()->getFlashdata('success'));

        self::assertCount(1, $this->launcher->commands);
        self::assertSame($this->tireId, $this->launcher->commands[0]->neumaticId);
        self::assertSame(10, $this->launcher->commands[0]->equipmentId);

        $tire = $this->database->table('neumaticos')->where('id', $this->tireId)->get()->getRowArray();
        self::assertSame('EN_REPARACION', $tire['estado']);
    }

    public function testAViewerIsDeniedWithoutChangingAnything(): void
    {
        $response = $this->actingAs(13)
            ->post('neumaticos/' . $this->tireId . '/gomeria', $this->form(['motivo' => 'Pinchadura en ruta']));

        $response->assertStatus(403);
        self::assertCount(0, $this->launcher->commands);

        $tire = $this->database->table('neumaticos')->where('id', $this->tireId)->get()->getRowArray();
        self::assertSame('NUEVA', $tire['estado']);
        self::assertSame(1, $this->database->table('neumatico_estado_historial')
            ->where('neumatico_id', $this->tireId)->countAllResults());
    }

    public function testATireOfAnotherCompanyIsNotFoundAndNothingChanges(): void
    {
        $otherTire = (int) $this->database->table('neumaticos')->where('numero', 'OTRA 1')->get()->getRowArray()['id'];

        $response = $this->actingAs(12)
            ->post('neumaticos/' . $otherTire . '/gomeria', $this->form(['motivo' => 'Pinchadura en ruta']));

        $response->assertRedirectTo(base_url('neumaticos/' . $otherTire) . '#gomeria');
        self::assertSame(
            'El neumático solicitado no existe o no está autorizado.',
            (string) session()->getFlashdata('error'),
        );
        self::assertCount(0, $this->launcher->commands);

        $tire = $this->database->table('neumaticos')->where('id', $otherTire)->get()->getRowArray();
        self::assertSame('NUEVA', $tire['estado']);
        self::assertSame(1, $this->database->table('neumatico_estado_historial')
            ->where('neumatico_id', $otherTire)->countAllResults());
    }

    /**
     * Regresión del enlace "Ver OT" de la ficha del neumático: el controlador
     * armaba la `url` sobre el resultado de `?? []` y nunca llegaba al payload.
     * La OT se vincula con las tablas reales de WorkOrders y la `url` se verifica
     * sobre el payload que el controlador entrega a la vista, no sobre un arreglo
     * preparado a mano.
     */
    public function testTheTireDetailCarriesTheWorkOrderUrl(): void
    {
        $this->database->table('ordenes_trabajo')->insert([
            'id'              => 501,
            'empresa_id'      => 7,
            'numero'          => 'OT-2026-000501',
            'fecha_apertura'  => '2026-11-21 09:00:00',
            'estado'          => 'EMITIDA',
        ]);
        $this->database->table('orden_neumaticos')->insert([
            'empresa_id'   => 7,
            'orden_id'     => 501,
            'neumatico_id' => $this->tireId,
            'motivo'       => 'Pinchadura en ruta',
        ]);

        // La vista real no puede renderizarse en la suite (FCPATH apunta a un
        // `public/` que el layout plano no tiene). Se reemplaza solo el renderer
        // para capturar el payload tal como el controlador se lo entrega a la
        // vista; routing, sesión, caso de uso y adaptadores son los reales.
        $renderer = new PayloadCapturingRenderer();
        Services::injectMock('renderer', $renderer);

        $response = $this->actingAs(13)->get('neumaticos/' . $this->tireId);
        $response->assertStatus(200);

        $orders = $renderer->data['appPayload']['data']['gomeria']['orders'] ?? [];
        self::assertCount(1, $orders);
        self::assertSame(501, $orders[0]['id']);
        self::assertSame('OT-2026-000501', $orders[0]['number']);
        self::assertSame(base_url('mantenimiento/ordenes/501/imprimir'), $orders[0]['url']);
    }

    /**
     * Sesión con `usuario_id`: el AuthFilter real carga el actor desde la base.
     */
    private function actingAs(int $userId): self
    {
        $this->withSession(['usuario_id' => $userId]);

        return $this;
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function form(array $fields): array
    {
        return $fields + [csrf_token() => csrf_hash()];
    }

    private function registerExtractedTire(int $companyId, int $branchId, int $equipmentId, string $number): int
    {
        $tire = Neumatic::register($companyId, $branchId, new NeumaticNumber($number), new DateTimeImmutable('2026-11-01'));
        $tire->mount($equipmentId, new NeumaticPosition(2, 'D', 'I'), new DateTimeImmutable('2026-11-02 08:00:00'), 100_000);
        $tire->remove(new DateTimeImmutable('2026-11-20 17:00:00'), 112_500);

        return (new CodeIgniterNeumaticRepository($this->database))->add($tire, 12);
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
        ]);
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Operador'],
            ['id' => 2, 'nombre' => 'Consulta'],
        ]);
        $this->database->table('permisos')->insertBatch([
            ['id' => 1, 'clave' => 'neumaticos.operar'],
            ['id' => 2, 'clave' => 'neumaticos.ver'],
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
            ['usuario_id' => 13, 'sucursal_id' => 1],
        ]);
    }

    private function buildNeumaticSchema(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El flujo HTTP de gomería requiere sqlite3.');
        }

        require_once APPPATH . 'Database/Migrations/2026-11-25-100000_CreateNeumaticosTables.php';
        require_once APPPATH . 'Database/Migrations/2026-11-25-150000_CreateNeumaticoColocaciones.php';

        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre VARCHAR(100) NOT NULL)');
        $this->database->query(
            'CREATE TABLE equipos ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, sucursal_id INTEGER NOT NULL, '
            . 'tipo_equipo_id INTEGER NOT NULL, codigo VARCHAR(50) NOT NULL, patente VARCHAR(20) NULL, '
            . "estado VARCHAR(20) NOT NULL DEFAULT 'ACTIVO', deleted_at DATETIME NULL, UNIQUE (empresa_id, id))"
        );
        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'nombre' => 'Tractor'],
            ['id' => 2, 'nombre' => 'Tractor'],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => 7, 'sucursal_id' => 1, 'tipo_equipo_id' => 1, 'codigo' => 'M10', 'patente' => 'AB123CD'],
            ['id' => 20, 'empresa_id' => 8, 'sucursal_id' => 9, 'tipo_equipo_id' => 2, 'codigo' => 'M20', 'patente' => 'XY987ZW'],
        ]);

        (new CreateNeumaticosTables(Database::forge($this->database)))->up();
        (new CreateNeumaticoColocaciones(Database::forge($this->database)))->up();
    }

    /**
     * Tablas mínimas que usa `CodeIgniterNeumaticGomeriaOrderHistory` para
     * leer las órdenes de gomería vinculadas al neumático.
     */
    private function buildWorkOrderLinkSchema(): void
    {
        $this->database->query(
            'CREATE TABLE ordenes_trabajo ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, numero VARCHAR(30) NOT NULL, '
            . 'fecha_apertura DATETIME NULL, estado VARCHAR(20) NOT NULL)'
        );
        $this->database->query(
            'CREATE TABLE orden_neumaticos ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER NOT NULL, orden_id INTEGER NOT NULL, '
            . 'neumatico_id INTEGER NOT NULL, motivo VARCHAR(255) NULL, created_at DATETIME NULL, created_by INTEGER NULL)'
        );
    }

    private function dropTables(): void
    {
        $tables = [
            'orden_neumaticos', 'ordenes_trabajo',
            'neumatico_colocaciones', 'neumatico_estado_historial', 'neumaticos', 'neumaticos_estados',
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

final class NeverRecordingNeumaticReadings implements NeumaticReadingRecorder
{
    public function record(ActorContext $actor, int $equipmentId, DateTimeImmutable $at, int $kilometers, string $reference): void
    {
        throw new RuntimeException('Un neumático ya extraído no debe generar una lectura nueva.');
    }
}

final class RecordingGomeriaLauncher implements GomeriaOrderLauncher
{
    /** @var list<LaunchGomeriaOrderCommand> */
    public array $commands = [];

    public function launch(ActorContext $actor, LaunchGomeriaOrderCommand $command): GomeriaOrderResult
    {
        $this->commands[] = $command;

        return new GomeriaOrderResult(501, '2026-000123');
    }
}

/**
 * Renderer que conserva los datos que el controlador entrega a la vista.
 *
 * El layout plano no tiene `public/`, así que en la suite FCPATH no contiene el
 * bundle de Vite y la vista `app` no puede renderizarse. Este doble permite
 * verificar el payload real sin alterar el resto del stack.
 */
final class PayloadCapturingRenderer implements RendererInterface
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
