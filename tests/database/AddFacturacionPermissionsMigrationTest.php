<?php

declare(strict_types=1);

use App\Database\Migrations\AddFacturacionPermissions;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Los permisos de Facturación se crean pero no se asignan a ningún rol: la
 * funcionalidad queda apagada hasta que un administrador la habilite.
 */
final class AddFacturacionPermissionsMigrationTest extends TestCase
{
    private const CLAVES = [
        'facturacion.ver',
        'facturacion.emitir',
        'facturacion.imprimir',
        'facturacion.configurar',
    ];

    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la migración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE permisos (id INTEGER PRIMARY KEY AUTOINCREMENT, clave TEXT UNIQUE, descripcion TEXT, created_at TEXT NULL, updated_at TEXT NULL)');
        $this->database->query('CREATE TABLE roles (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE rol_permisos (id INTEGER PRIMARY KEY AUTOINCREMENT, rol_id INTEGER, permiso_id INTEGER, created_at TEXT NULL)');
        $this->database->table('roles')->insertBatch([
            ['id' => 1, 'nombre' => 'Administrador'],
            ['id' => 2, 'nombre' => 'Consulta'],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100600_AddFacturacionPermissions.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCreaLosCuatroPermisosSinAsignarlosANingunRol(): void
    {
        $migration = new AddFacturacionPermissions(Database::forge($this->database));
        $migration->up();
        // Idempotente: una segunda ejecución no duplica permisos.
        $migration->up();

        foreach (self::CLAVES as $clave) {
            self::assertSame(1, $this->database->table('permisos')->where('clave', $clave)->countAllResults(), 'Falta o se duplicó ' . $clave);
        }
        self::assertSame(4, $this->database->table('permisos')->countAllResults());
        self::assertSame(0, $this->database->table('rol_permisos')->countAllResults());
    }

    public function testNoDuplicaUnPermisoQueYaExistia(): void
    {
        $this->database->table('permisos')->insert([
            'clave' => 'facturacion.ver',
            'descripcion' => 'Permiso preexistente',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        $migration = new AddFacturacionPermissions(Database::forge($this->database));
        $migration->up();

        self::assertSame(4, $this->database->table('permisos')->countAllResults());
        $existing = $this->database->table('permisos')->where('clave', 'facturacion.ver')->get()->getRowArray();
        self::assertSame('Permiso preexistente', $existing['descripcion']);
    }

    public function testDownEliminaLosPermisosYSusAsignaciones(): void
    {
        $migration = new AddFacturacionPermissions(Database::forge($this->database));
        $migration->up();
        $permission = $this->database->table('permisos')->where('clave', 'facturacion.emitir')->get()->getRowArray();
        $this->database->table('rol_permisos')->insert([
            'rol_id' => 1,
            'permiso_id' => (int) $permission['id'],
            'created_at' => '2026-12-11 10:00:00',
        ]);

        $migration->down();

        self::assertSame(0, $this->database->table('permisos')->whereIn('clave', self::CLAVES)->countAllResults());
        self::assertSame(0, $this->database->table('rol_permisos')->countAllResults());

        // Volver a subir deja otra vez los cuatro permisos y ninguna asignación.
        $migration->up();
        self::assertSame(4, $this->database->table('permisos')->whereIn('clave', self::CLAVES)->countAllResults());
        self::assertSame(0, $this->database->table('rol_permisos')->countAllResults());
    }
}
