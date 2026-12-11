<?php

declare(strict_types=1);

use App\Database\Migrations\CreateComprobantesVenta;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CreateComprobantesVentaMigrationTest extends TestCase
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
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, nombre TEXT)');
        $this->database->query('CREATE UNIQUE INDEX uq_clientes_empresa_id ON clientes (empresa_id, id)');
        $this->database->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa de prueba'],
            ['id' => 8, 'razon_social' => 'Otra empresa'],
        ]);
        $this->database->table('clientes')->insertBatch([
            ['id' => 1, 'empresa_id' => 7, 'nombre' => 'Cliente de la empresa 7'],
            ['id' => 2, 'empresa_id' => 8, 'nombre' => 'Cliente de la empresa 8'],
        ]);

        require_once APPPATH . 'Database/Migrations/2026-12-11-100300_CreateComprobantesVenta.php';
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testUpCreaLaTablaConSusColumnasEIndices(): void
    {
        $migration = new CreateComprobantesVenta(Database::forge($this->database));
        $migration->up();
        $migration->up();

        self::assertTrue($this->database->tableExists('comprobantes_venta'));
        $expected = [
            'id', 'empresa_id', 'cliente_id', 'tipo_comprobante', 'punto_venta', 'numero',
            'external_reference', 'fecha', 'concepto', 'moneda', 'cotizacion',
            'imp_total', 'imp_neto', 'imp_iva', 'imp_trib', 'imp_tot_conc', 'imp_op_ex',
            'estado', 'cae', 'cae_vencimiento', 'observaciones', 'anulado',
            'anulacion_motivo', 'created_at', 'updated_at',
        ];
        foreach ($expected as $column) {
            self::assertTrue($this->database->fieldExists($column, 'comprobantes_venta'), 'Falta la columna ' . $column);
        }

        $indexes = $this->database->getIndexData('comprobantes_venta');
        self::assertSame(
            ['empresa_id', 'tipo_comprobante', 'punto_venta', 'numero'],
            $indexes['uq_comprobantes_venta_numero']->fields,
        );
        self::assertSame(
            ['empresa_id', 'external_reference'],
            $indexes['uq_comprobantes_venta_referencia']->fields,
        );
        self::assertArrayHasKey('idx_comprobantes_venta_cliente', $indexes);
        self::assertArrayHasKey('idx_comprobantes_venta_estado', $indexes);
        self::assertArrayHasKey('idx_comprobantes_venta_periodo', $indexes);
    }

    public function testVariosBorradoresSinNumeroPeroNumeroAutorizadoUnico(): void
    {
        (new CreateComprobantesVenta(Database::forge($this->database)))->up();

        $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-a']));
        // Dos borradores sin número en el mismo tipo y punto de venta: permitido.
        $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-b']));
        self::assertSame(2, $this->database->table('comprobantes_venta')->countAllResults());

        // La referencia externa es idempotente por empresa.
        try {
            $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-a', 'numero' => 99]));
            self::fail('No se puede repetir external_reference en la misma empresa.');
        } catch (DatabaseException) {
            self::assertSame(2, $this->database->table('comprobantes_venta')->countAllResults());
        }

        $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-c', 'numero' => 10]));
        try {
            $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-d', 'numero' => 10]));
            self::fail('No se puede repetir número autorizado en la misma empresa, tipo y punto de venta.');
        } catch (DatabaseException) {
            self::assertSame(3, $this->database->table('comprobantes_venta')->countAllResults());
        }

        // La misma referencia en otra empresa es otra emisión.
        $this->database->table('comprobantes_venta')->insert($this->row([
            'empresa_id' => 8, 'cliente_id' => 2, 'external_reference' => 'ref-a',
        ]));

        // El mismo número en otro punto de venta o en otro tipo es otro comprobante.
        $this->database->table('comprobantes_venta')->insert($this->row([
            'external_reference' => 'ref-e', 'numero' => 10, 'punto_venta' => 2,
        ]));
        $this->database->table('comprobantes_venta')->insert($this->row([
            'external_reference' => 'ref-f', 'numero' => 10, 'tipo_comprobante' => 1,
        ]));
        self::assertSame(6, $this->database->table('comprobantes_venta')->countAllResults());
    }

    public function testDownEsSeguroConLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVenta(Database::forge($this->database));
        $migration->up();
        $this->database->table('comprobantes_venta')->insert($this->row(['external_reference' => 'ref-a']));
        self::assertTrue($this->database->table('comprobantes_venta')->countAllResults() > 0);
        self::assertTrue($this->database->tableExists('comprobantes_venta'));

        $this->expectException(RuntimeException::class);
        $migration->down();
    }

    public function testDownEliminaLaTablaVaciaYPermiteVolverASubir(): void
    {
        $migration = new CreateComprobantesVenta(Database::forge($this->database));
        $migration->up();
        $migration->down();
        self::assertFalse($this->database->tableExists('comprobantes_venta'));

        $migration->up();
        self::assertTrue($this->database->tableExists('comprobantes_venta'));
    }

    /** @return array<string, mixed> */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'empresa_id' => 7,
            'cliente_id' => 1,
            'tipo_comprobante' => 6,
            'punto_venta' => 1,
            'numero' => null,
            'external_reference' => 'ref-base',
            'fecha' => '2026-12-11',
            'concepto' => 1,
            'moneda' => 'PES',
            'cotizacion' => '1.0000',
            'imp_total' => '121.00',
            'imp_neto' => '100.00',
            'imp_iva' => '21.00',
            'imp_trib' => '0.00',
            'imp_tot_conc' => '0.00',
            'imp_op_ex' => '0.00',
            'estado' => 'BORRADOR',
            'anulado' => 0,
        ], $overrides);
    }
}
