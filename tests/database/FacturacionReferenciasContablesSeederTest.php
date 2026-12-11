<?php

declare(strict_types=1);

use App\Database\Seeds\FacturacionReferenciasContablesSeeder;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El seeder carga las alícuotas estándar de ARCA en cada empresa activa y es
 * idempotente: correrlo de nuevo no duplica filas ni reescribe las que ya
 * existen.
 */
final class FacturacionReferenciasContablesSeederTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La prueba del seeder requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query(
            'CREATE TABLE empresas (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                razon_social TEXT NOT NULL,
                estado INTEGER NOT NULL DEFAULT 1,
                deleted_at TEXT NULL
            )',
        );
        $this->database->query(
            'CREATE TABLE facturacion_referencias_contables (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                empresa_id INTEGER NOT NULL,
                codigo_arca INTEGER NOT NULL,
                nombre TEXT NOT NULL,
                porcentaje DECIMAL(6,3) NOT NULL,
                activo INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )',
        );
        $this->database->query(
            'CREATE UNIQUE INDEX uq_facturacion_referencias_empresa_codigo
                ON facturacion_referencias_contables (empresa_id, codigo_arca)',
        );
        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa de prueba', 'estado' => 1, 'deleted_at' => null],
            ['id' => 8, 'razon_social' => 'Otra empresa', 'estado' => 1, 'deleted_at' => null],
            ['id' => 9, 'razon_social' => 'Empresa eliminada', 'estado' => 0, 'deleted_at' => '2026-12-01 00:00:00'],
        ]);

        require_once APPPATH . 'Database/Seeds/FacturacionReferenciasContablesSeeder.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCargaLasAlicuotasEstandarEnCadaEmpresaYEsIdempotente(): void
    {
        $seeder = $this->seeder();
        $seeder->run();

        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());
        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 8)->countAllResults());
        self::assertSame(0, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 9)->countAllResults());
        self::assertSame(12, $this->database->table('facturacion_referencias_contables')->countAllResults());

        $porcentajes = [];
        foreach ($this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->get()->getResultArray() as $row) {
            $porcentajes[(int) $row['codigo_arca']] = (float) $row['porcentaje'];
        }
        self::assertSame([
            3 => 0.0,
            4 => 10.5,
            5 => 21.0,
            6 => 27.0,
            8 => 5.0,
            9 => 2.5,
        ], $porcentajes);

        // Segunda ejecución: no duplica.
        $seeder->run();
        self::assertSame(12, $this->database->table('facturacion_referencias_contables')->countAllResults());

        // Si falta una fila, la vuelve a crear sin tocar las demás.
        $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->where('codigo_arca', 8)->delete();
        $seeder->run();
        self::assertSame(12, $this->database->table('facturacion_referencias_contables')->countAllResults());
        self::assertSame(1, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->where('codigo_arca', 8)->countAllResults());
    }

    public function testNoPisaUnaAlicuotaYaCargada(): void
    {
        $this->database->table('facturacion_referencias_contables')->insert([
            'empresa_id' => 7,
            'codigo_arca' => 5,
            'nombre' => 'IVA personalizado',
            'porcentaje' => '20.000',
            'activo' => 1,
        ]);

        $this->seeder()->run();

        $row = $this->database->table('facturacion_referencias_contables')
            ->where('empresa_id', 7)->where('codigo_arca', 5)->get()->getRowArray();
        self::assertSame('IVA personalizado', $row['nombre']);
        self::assertSame(20.0, (float) $row['porcentaje']);
        self::assertSame(6, $this->database->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());
    }

    private function seeder(): FacturacionReferenciasContablesSeeder
    {
        return new FacturacionReferenciasContablesSeeder(config('Database'), $this->database);
    }
}
