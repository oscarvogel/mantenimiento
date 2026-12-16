<?php

declare(strict_types=1);

namespace Tests\Unit\Application\WorkOrders;

use App\Infrastructure\WorkOrders\CodeIgniterWorkOrderPrintReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterWorkOrderPrintReadModelTest extends TestCase
{
    private const EMPRESA = 5;
    private const OTRA_EMPRESA = 9;

    private BaseConnection $database;
    private CodeIgniterWorkOrderPrintReadModel $readModel;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La lectura de impresión de OT requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seed();

        $this->readModel = new CodeIgniterWorkOrderPrintReadModel($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testReturnsCostLinesInIdOrderForTheScopedOrder(): void
    {
        $order = $this->readModel->findScoped(self::EMPRESA, null, 201);

        self::assertNotNull($order);
        self::assertSame(201, (int) $order['id']);
        self::assertSame([
            [
                'category' => 'MANO_OBRA',
                'name' => 'Mano de obra mecánica',
                'quantity' => 2.5,
                'unitPrice' => 10000.0,
                'amount' => 25000.0,
                'priceOrigin' => 'LISTA',
            ],
            [
                'category' => 'REPUESTO',
                'name' => 'Filtro de aceite',
                'quantity' => 1.0,
                'unitPrice' => 4500.5,
                'amount' => 4500.5,
                'priceOrigin' => 'AJUSTADO',
            ],
        ], $order['costLines']);
    }

    public function testReturnsEmptyCostLinesWhenTheOrderHasNoSnapshot(): void
    {
        $order = $this->readModel->findScoped(self::EMPRESA, null, 202);

        self::assertNotNull($order);
        self::assertSame([], $order['costLines']);
    }

    public function testReturnsNullWhenTheOrderIsOutsideCompanyBranchOrDoesNotExist(): void
    {
        self::assertNull($this->readModel->findScoped(self::EMPRESA, [8], 201), 'Sucursal fuera del alcance.');
        self::assertNull($this->readModel->findScoped(self::EMPRESA, null, 203), 'Otra empresa.');
        self::assertNull($this->readModel->findScoped(self::EMPRESA, null, 999), 'Inexistente.');
    }

    public function testDoesNotLeakCostLinesFromAnotherCompanyWithTheSameOrderId(): void
    {
        $order = $this->readModel->findScoped(self::EMPRESA, null, 202);

        self::assertNotNull($order);
        self::assertNotContains('Concepto ajeno', array_column($order['costLines'], 'name'));
    }

    private function createSchema(): void
    {
        $this->database->query(
            'CREATE TABLE ordenes_trabajo (
                id INTEGER PRIMARY KEY, numero TEXT, empresa_id INTEGER, sucursal_id INTEGER, equipo_id INTEGER,
                tipo_servicio_id INTEGER NULL, responsable_usuario_id INTEGER NULL, origen TEXT, estado TEXT,
                prioridad TEXT, fecha_apertura TEXT, fecha_inicio TEXT NULL, fecha_finalizacion TEXT NULL,
                km_ingreso TEXT NULL, horas_ingreso TEXT NULL, km_salida TEXT NULL, horas_salida TEXT NULL,
                diagnostico TEXT NULL, trabajo_realizado TEXT NULL, costo_mano_obra TEXT, costo_repuestos TEXT,
                otros_costos TEXT, costo_total TEXT, observaciones TEXT NULL
            )'
        );
        $this->database->query(
            'CREATE TABLE equipos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT, patente TEXT NULL, chasis TEXT NULL
            )'
        );
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT)');
        $this->database->query('CREATE TABLE tipos_servicio (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query(
            'CREATE TABLE orden_tareas (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, orden_id INTEGER, descripcion_solicitada TEXT,
                trabajo_realizado TEXT NULL, estado TEXT, obligatoria INTEGER, orden INTEGER, observaciones TEXT NULL
            )'
        );
        // DECIMAL declarado TEXT en SQLite para replicar lo que devuelve MySQL (cadena con escala).
        $this->database->query(
            'CREATE TABLE orden_costos (
                id INTEGER PRIMARY KEY, empresa_id INTEGER, orden_id INTEGER, concepto_id INTEGER NULL,
                categoria TEXT, nombre TEXT, cantidad TEXT, importe_unitario TEXT, importe TEXT,
                origen_precio TEXT, created_at TEXT NULL, created_by INTEGER NULL
            )'
        );
    }

    private function seed(): void
    {
        $this->database->table('sucursales')->insertBatch([
            ['id' => 7, 'empresa_id' => self::EMPRESA, 'nombre' => 'Central'],
            ['id' => 8, 'empresa_id' => self::EMPRESA, 'nombre' => 'Sur'],
            ['id' => 4, 'empresa_id' => self::OTRA_EMPRESA, 'nombre' => 'Otra'],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 10, 'empresa_id' => self::EMPRESA, 'codigo' => 'SCANIA-01', 'patente' => 'AB123CD', 'chasis' => 'CH1'],
            ['id' => 12, 'empresa_id' => self::OTRA_EMPRESA, 'codigo' => 'AJENO-01', 'patente' => 'OT999OT', 'chasis' => 'CH2'],
        ]);
        $this->database->table('tipos_servicio')->insert(['id' => 1, 'nombre' => 'Service mayor']);
        $this->database->table('usuarios')->insert(['id' => 22, 'nombre' => 'Responsable']);

        $this->database->table('ordenes_trabajo')->insertBatch([
            $this->order(201, 'OT-0201', self::EMPRESA, 7, 10, 22),
            $this->order(202, 'OT-0202', self::EMPRESA, 7, 10, 22),
            $this->order(203, 'OT-0203', self::OTRA_EMPRESA, 4, 12, 22),
            $this->order(204, 'OT-0204', self::EMPRESA, 8, 10, 22),
        ]);
        $this->database->table('orden_costos')->insertBatch([
            ['id' => 10, 'empresa_id' => self::EMPRESA, 'orden_id' => 201, 'concepto_id' => 1, 'categoria' => 'MANO_OBRA', 'nombre' => 'Mano de obra mecánica', 'cantidad' => '2.500', 'importe_unitario' => '10000.0000', 'importe' => '25000.00', 'origen_precio' => 'LISTA', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 22],
            ['id' => 11, 'empresa_id' => self::EMPRESA, 'orden_id' => 201, 'concepto_id' => 2, 'categoria' => 'REPUESTO', 'nombre' => 'Filtro de aceite', 'cantidad' => '1.000', 'importe_unitario' => '4500.5000', 'importe' => '4500.50', 'origen_precio' => 'AJUSTADO', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 22],
            ['id' => 12, 'empresa_id' => self::EMPRESA, 'orden_id' => 204, 'concepto_id' => 1, 'categoria' => 'OTRO', 'nombre' => 'Otro costo', 'cantidad' => '1.000', 'importe_unitario' => '100.0000', 'importe' => '100.00', 'origen_precio' => 'INFORMADO', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 22],
            ['id' => 13, 'empresa_id' => self::OTRA_EMPRESA, 'orden_id' => 202, 'concepto_id' => null, 'categoria' => 'OTRO', 'nombre' => 'Concepto ajeno', 'cantidad' => '1.000', 'importe_unitario' => '999.0000', 'importe' => '999.00', 'origen_precio' => 'INFORMADO', 'created_at' => '2026-08-30 10:00:00', 'created_by' => 44],
        ]);
    }

    /** @return array<string,mixed> */
    private function order(int $id, string $numero, int $empresaId, int $sucursalId, int $equipoId, int $responsableId): array
    {
        return [
            'id' => $id,
            'numero' => $numero,
            'empresa_id' => $empresaId,
            'sucursal_id' => $sucursalId,
            'equipo_id' => $equipoId,
            'responsable_usuario_id' => $responsableId,
            'tipo_servicio_id' => 1,
            'origen' => 'PREVENTIVO',
            'estado' => 'FINALIZADA',
            'prioridad' => 'MEDIA',
            'fecha_apertura' => '2026-08-30 08:00:00',
            'fecha_inicio' => '2026-08-30 09:00:00',
            'fecha_finalizacion' => '2026-08-30 10:00:00',
            'km_ingreso' => '1000',
            'horas_ingreso' => '500',
            'km_salida' => '1050',
            'horas_salida' => '505',
            'diagnostico' => null,
            'trabajo_realizado' => 'Service completo',
            'costo_mano_obra' => '25000.00',
            'costo_repuestos' => '4500.50',
            'otros_costos' => '0.00',
            'costo_total' => '29500.50',
            'observaciones' => null,
        ];
    }
}
