<?php

declare(strict_types=1);

use App\Database\Migrations\CreateNeumaticosTables;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Database;
use Config\Services;

/**
 * Alta rápida de maestros de Neumáticos desde el combo del formulario, por HTTP.
 *
 * Cubre el permiso por ruta, CSRF, la respuesta JSON que espera el combo y los
 * errores humanos: nombre tomado, modelo sin marca y maestros que no se crean
 * desde ese formulario (depósitos). El scope por empresa lo prueban los tests
 * del caso de uso.
 */
final class NeumaticQuickCreateHttpTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private \CodeIgniter\Database\BaseConnection $database;
    private string $originalPrefix = '';

    protected function setUp(): void
    {
        Services::reset();
        parent::setUp();

        $this->database = db_connect();
        // El grupo `tests` trae DBPrefix `db_`; el esquema usa los nombres
        // reales de las migraciones, sin prefijo.
        $this->originalPrefix = $this->database->getPrefix();
        $this->database->setPrefix('');
        $this->buildIdentitySchema();
        $this->buildNeumaticSchema();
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

    public function testAnOperatorCreatesABrandAndGetsItBackToSelectIt(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'marcas',
            'nombre' => '  Michelin  ',
        ]));

        $response->assertStatus(200);
        $payload = json_decode($response->getJSON(), true);
        self::assertSame('Michelin', $payload['item']['name']);
        self::assertIsInt($payload['item']['id']);
        self::assertNull($payload['item']['brandId']);
        self::assertSame('csrf_test_name', $payload['csrf']['name']);

        $row = $this->database->table('neumatico_marcas')->where('id', $payload['item']['id'])->get()->getRowArray();
        self::assertSame('Michelin', $row['nombre']);
        self::assertSame(7, (int) $row['empresa_id']);
        self::assertSame(1, (int) $row['activo']);
    }

    public function testAModelIsCreatedUnderTheChosenBrand(): void
    {
        $brandId = $this->createBrand('Michelin');

        $payload = $this->json($this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'modelos',
            'nombre' => 'X Multi D',
            'marca_id' => (string) $brandId,
        ])));

        self::assertSame('X Multi D', $payload['item']['name']);
        self::assertSame($brandId, $payload['item']['brandId']);
        $row = $this->database->table('neumatico_modelos')->where('id', $payload['item']['id'])->get()->getRowArray();
        self::assertSame($brandId, (int) $row['marca_id']);
    }

    public function testACoverTypeIsCreatedWithTheNameThatComesFromTheCombo(): void
    {
        $payload = $this->json($this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'tipos-cubierta',
            'nombre' => 'Radial',
        ])));

        self::assertSame('Radial', $payload['item']['name']);
        $row = $this->database->table('neumatico_tipos_cubierta')->where('id', $payload['item']['id'])->get()->getRowArray();
        self::assertSame('Radial', $row['descripcion']);
    }

    public function testADuplicateNameIsA422WithTheMessageForTheComboAndCreatesNothing(): void
    {
        $this->createBrand('Michelin');

        $response = $this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'marcas',
            'nombre' => 'MICHELIN',
        ]));

        $response->assertStatus(422);
        $payload = json_decode($response->getJSON(), true);
        self::assertSame('Ya existe la marca "MICHELIN" en la empresa.', $payload['error']);
        self::assertSame(1, $this->database->table('neumatico_marcas')->countAllResults());
    }

    public function testAModelWithoutABrandIsRejected(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'modelos',
            'nombre' => 'X Multi D',
        ]));

        $response->assertStatus(422);
        self::assertSame('Elegí una marca activa para el modelo.', json_decode($response->getJSON(), true)['error']);
        self::assertSame(0, $this->database->table('neumatico_modelos')->countAllResults());
    }

    public function testDepositsAreNotCreatedFromTheTireForm(): void
    {
        $response = $this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'depositos',
            'nombre' => 'Central',
        ]));

        $response->assertStatus(422);
        self::assertSame(
            'Desde el formulario del neumático solo se pueden crear marcas, modelos y tipos de cubierta.',
            json_decode($response->getJSON(), true)['error'],
        );
        self::assertSame(0, $this->database->table('depositos')->countAllResults());
    }

    public function testAViewerGets403AndNothingIsCreated(): void
    {
        $response = $this->actingAs(13)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'marcas',
            'nombre' => 'Michelin',
        ]));

        $response->assertStatus(403);
        self::assertSame(0, $this->database->table('neumatico_marcas')->countAllResults());
    }

    public function testWithoutCsrfTheRequestIsRejected(): void
    {
        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);

        $this->actingAs(12)->post('neumaticos/maestros/rapido', ['catalogo' => 'marcas', 'nombre' => 'Michelin']);
    }

    private function createBrand(string $name): int
    {
        return (int) $this->json($this->actingAs(12)->post('neumaticos/maestros/rapido', $this->form([
            'catalogo' => 'marcas',
            'nombre' => $name,
        ])))['item']['id'];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(\CodeIgniter\Test\TestResponse $response): array
    {
        $response->assertStatus(200);

        return json_decode($response->getJSON(), true);
    }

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
            $this->markTestSkipped('El alta rápida de maestros requiere sqlite3.');
        }

        require_once APPPATH . 'Database/Migrations/2026-11-25-100000_CreateNeumaticosTables.php';

        (new CreateNeumaticosTables(Database::forge($this->database)))->up();
    }

    private function dropTables(): void
    {
        $tables = [
            'deposito_movimientos', 'deposito_stock', 'depositos',
            'neumatico_estado_historial', 'neumaticos', 'neumaticos_estados',
            'neumatico_tipos_cubierta', 'neumatico_modelos', 'neumatico_marcas',
            'usuario_sucursales', 'rol_permisos', 'permisos', 'usuario_roles', 'roles',
            'usuarios', 'sucursales', 'empresa_configuracion_presentacion', 'empresas',
        ];

        $forge = Database::forge($this->database);
        foreach ($tables as $table) {
            $forge->dropTable($table, true);
        }
    }
}
