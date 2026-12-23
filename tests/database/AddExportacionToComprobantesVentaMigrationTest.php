<?php

declare(strict_types=1);

use App\Database\Migrations\AddExportacionToComprobantesVenta;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class AddExportacionToComprobantesVentaMigrationTest extends TestCase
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

        $this->database->query(
            'CREATE TABLE comprobantes_venta ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, tipo_comprobante INT NOT NULL, '
            . 'concepto INT NOT NULL, fecha_vencimiento_pago DATE NULL)'
        );
        $this->database->query(
            'CREATE TABLE comprobantes_venta_detalle ('
            . 'id INTEGER PRIMARY KEY, comprobante_id INTEGER NOT NULL, secuencia INT NOT NULL, equipo_id INT NULL)'
        );
        $this->database->table('comprobantes_venta')->insert([
            'id' => 1, 'empresa_id' => 4, 'tipo_comprobante' => 11, 'concepto' => 1,
        ]);
        $this->database->table('comprobantes_venta_detalle')->insert([
            'id' => 1, 'comprobante_id' => 1, 'secuencia' => 1,
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-23-100100_AddExportacionToComprobantesVenta.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpAgregaLasColumnasDeEncabezadoYDetalleYEsIdempotente(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->database->resetDataCache();

        foreach ([
            'tipo_expo', 'dst_cmp', 'dst_cmp_nombre', 'domicilio_cliente', 'cuit_pais_cliente',
            'id_impositivo', 'forma_pago', 'incoterms', 'incoterms_ds', 'idioma_cbte',
            'fecha_pago', 'permiso_existente',
        ] as $columna) {
            self::assertTrue($this->database->fieldExists($columna, 'comprobantes_venta'), 'Falta ' . $columna);
        }
        foreach (['umed', 'codigo_exportacion', 'bonificacion'] as $columna) {
            self::assertTrue(
                $this->database->fieldExists($columna, 'comprobantes_venta_detalle'),
                'Falta ' . $columna
            );
        }

        $cabecera = $this->database->table('comprobantes_venta')->where('id', 1)->get()->getRowArray();
        self::assertNotNull($cabecera);
        self::assertNull($cabecera['tipo_expo']);
        self::assertNull($cabecera['fecha_pago']);
        self::assertNull($cabecera['permiso_existente']);

        $detalle = $this->database->table('comprobantes_venta_detalle')->where('id', 1)->get()->getRowArray();
        self::assertNotNull($detalle);
        self::assertNull($detalle['umed']);
        self::assertNull($detalle['codigo_exportacion']);
        self::assertNull($detalle['bonificacion']);
    }

    public function testDownEliminaLasColumnasSinTocarLosComprobantes(): void
    {
        $migration = $this->migration();
        $migration->up();
        $migration->down();
        $this->database->resetDataCache();

        foreach ([
            'tipo_expo', 'dst_cmp', 'dst_cmp_nombre', 'domicilio_cliente', 'cuit_pais_cliente',
            'id_impositivo', 'forma_pago', 'incoterms', 'incoterms_ds', 'idioma_cbte',
            'fecha_pago', 'permiso_existente',
        ] as $columna) {
            self::assertFalse($this->database->fieldExists($columna, 'comprobantes_venta'), 'Sobró ' . $columna);
        }
        foreach (['umed', 'codigo_exportacion', 'bonificacion'] as $columna) {
            self::assertFalse(
                $this->database->fieldExists($columna, 'comprobantes_venta_detalle'),
                'Sobró ' . $columna
            );
        }

        self::assertSame(1, $this->database->table('comprobantes_venta')->countAllResults());
        self::assertSame(1, $this->database->table('comprobantes_venta_detalle')->countAllResults());
    }

    public function testUpYDownSinTablasNoFallan(): void
    {
        $this->database->query('DROP TABLE comprobantes_venta_detalle');
        $this->database->query('DROP TABLE comprobantes_venta');
        $this->database->resetDataCache();

        $migration = $this->migration();
        $migration->up();
        $migration->down();

        self::assertFalse($this->database->tableExists('comprobantes_venta'));
    }

    private function migration(): AddExportacionToComprobantesVenta
    {
        return new AddExportacionToComprobantesVenta(Database::forge($this->database));
    }
}
