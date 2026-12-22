<?php

declare(strict_types=1);

use App\Database\Migrations\AddTextoEnriquecidoToComprobantesVenta;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * La migración amplía la descripción del renglón a TEXT y limpia solo las
 * observaciones que eran el detalle de ARCA copiado por el código anterior.
 */
final class AddTextoEnriquecidoToComprobantesVentaMigrationTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba de la migración requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->database->query('CREATE TABLE comprobantes_venta (id INTEGER PRIMARY KEY, observaciones TEXT NULL)');
        $this->database->query(
            'CREATE TABLE comprobantes_venta_detalle ('
            . 'id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL, descripcion VARCHAR(255) NOT NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_estados ('
            . 'id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL, detalle TEXT NULL)'
        );

        $this->database->table('comprobantes_venta')->insertBatch([
            ['id' => 1, 'observaciones' => 'El comprobante no cumple con los requisitos.'],
            ['id' => 2, 'observaciones' => 'Observación real del usuario'],
            ['id' => 3, 'observaciones' => null],
        ]);
        $this->database->table('comprobantes_venta_estados')->insertBatch([
            ['id' => 1, 'comprobante_id' => 1, 'detalle' => 'El comprobante no cumple con los requisitos.'],
            ['id' => 2, 'comprobante_id' => 2, 'detalle' => 'Otro detalle de ARCA'],
        ]);
        $this->database->table('comprobantes_venta_detalle')->insert([
            'id' => 1, 'comprobante_id' => 1, 'descripcion' => 'Servicio corto',
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-22-100000_AddTextoEnriquecidoToComprobantesVenta.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAmpliaLaDescripcionATextoYEsIdempotente(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        self::assertSame('TEXT', $this->tipoDescripcion());
    }

    public function testUpLimpiaSoloLaObservacionQueEsElDetalleDeArca(): void
    {
        $this->migration()->up();

        $filas = $this->database->table('comprobantes_venta')->orderBy('id', 'ASC')->get()->getResultArray();

        self::assertNull($filas[0]['observaciones'], 'La observación que coincide con el detalle de ARCA se limpia.');
        self::assertSame('Observación real del usuario', $filas[1]['observaciones'], 'La observación del usuario se conserva.');
        self::assertNull($filas[2]['observaciones']);
    }

    public function testDownRevierteACortoCuandoNingunaDescripcionSupera255(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();

        self::assertStringStartsWith('VARCHAR', $this->tipoDescripcion());
    }

    public function testDownLanzaConUnaDescripcionDe300CaracteresYDejaLaColumnaComoEstaba(): void
    {
        $migration = $this->migration();
        $migration->up();

        $this->database->table('comprobantes_venta_detalle')->insert([
            'id' => 2, 'comprobante_id' => 1, 'descripcion' => str_repeat('a', 300),
        ]);

        try {
            $migration->down();
            self::fail('El down() debe lanzar con una descripción de más de 255 caracteres.');
        } catch (DomainException $exception) {
            self::assertSame(
                'No se puede revertir: hay descripciones de renglón de más de 255 caracteres.',
                $exception->getMessage(),
            );
        }

        self::assertSame('TEXT', $this->tipoDescripcion(), 'La columna queda como estaba tras el down() rechazado.');
    }

    private function migration(): AddTextoEnriquecidoToComprobantesVenta
    {
        return new AddTextoEnriquecidoToComprobantesVenta(Database::forge($this->database));
    }

    private function tipoDescripcion(): string
    {
        $filas = $this->database->query("PRAGMA table_info('comprobantes_venta_detalle')")->getResultArray();
        foreach ($filas as $fila) {
            if ($fila['name'] === 'descripcion') {
                return strtoupper((string) $fila['type']);
            }
        }

        self::fail('Falta la columna descripcion.');

        return '';
    }
}
