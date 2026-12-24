<?php

declare(strict_types=1);

use App\Application\Identity\ActorContext;
use App\Application\Trips\GetDriverAccount;
use App\Application\Trips\GetOperationalTrip;
use App\Infrastructure\Trips\CodeIgniterDriverAccountReadModel;
use App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Paridad entre la cuenta corriente del chofer y el detalle del viaje: para los
 * mismos datos, el saldo que aporta un viaje finalizado sin pagar tiene que ser
 * exactamente settlement.total_ars de GetOperationalTrip.
 */
final class DriverAccountParityTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La paridad de cuenta del chofer requiere sqlite3.');
        }
        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->createSchema();
        $this->seedTrip();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testAccountTotalEqualsOperationalTripSettlementTotal(): void
    {
        $actor = new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.liquidacion_chofer.ver'], [10]);

        $detail = (new GetOperationalTrip(new CodeIgniterOperationalTripReadModel($this->database)))->execute($actor, 1);
        $account = (new GetDriverAccount(new CodeIgniterDriverAccountReadModel($this->database)))->execute($actor, 11);

        $settlementTotal = (float) $detail['settlement']['total_ars'];
        self::assertSame(120_000.0, $settlementTotal);
        self::assertSame($settlementTotal, (float) $account['current_balance_ars']);
        self::assertSame($settlementTotal, (float) $account['final_balance_ars']);
        self::assertCount(1, $account['pending_payments']);
        self::assertSame($settlementTotal, (float) $account['pending_payments'][0]['total_ars']);

        $signedSum = 0.0;
        foreach ($account['movements'] as $movement) {
            $signedSum += $movement['direccion'] === 'A_FAVOR' ? $movement['importe_ars'] : -$movement['importe_ars'];
        }
        self::assertSame($settlementTotal, round($signedSum, 2));
        self::assertSame($detail['settlement']['commission_ars'], (float) $account['movements'][0]['importe_ars']);
        self::assertSame($detail['settlement']['other_earnings_ars'], (float) $account['movements'][1]['importe_ars']);
        self::assertSame($detail['settlement']['driver_expenses_ars'], (float) $account['movements'][2]['importe_ars']);
        self::assertSame(100_000.0, (float) $account['movements'][3]['importe_ars']);
        self::assertSame('EN_CONTRA', $account['movements'][3]['direccion']);
    }

    public function testTwoAssignmentsForTheSameDriverMakeTheTripUnsettled(): void
    {
        $actor = new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.liquidacion_chofer.ver'], [10]);
        $this->database->table('empleados')->insert([
            'id' => 12, 'empresa_id' => 5, 'nombre' => 'Beto', 'apellido' => 'Benitez',
            'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null,
        ]);
        $this->database->table('viajes_operativos')->insert([
            'id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 7, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-11-10 08:00:00', 'fecha_regreso_planificada' => '2026-11-11 18:00:00',
            'fecha_salida_real' => '2026-11-10 09:00:00', 'fecha_regreso_real' => '2026-11-11 17:00:00',
            'km_salida' => 1000, 'km_regreso' => 1100, 'observaciones' => null, 'motivo_cancelacion' => null,
            'created_at' => '2026-11-10 08:00:00',
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 7, 'viaje_id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 12, 'desde' => '2026-11-10 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 10.0],
            ['id' => 8, 'viaje_id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 12, 'desde' => '2026-11-10 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 10.0],
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 7, 'viaje_id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
            'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 1000.0, 'anulado_at' => null,
        ]);

        $detail = (new GetOperationalTrip(new CodeIgniterOperationalTripReadModel($this->database)))->execute($actor, 7);
        $account = (new GetDriverAccount(new CodeIgniterDriverAccountReadModel($this->database)))->execute($actor, 12);

        self::assertNull($detail['settlement']);
        self::assertSame(0.0, $account['current_balance_ars']);
        self::assertSame([], $account['movements']);
        self::assertSame([], $account['pending_payments']);
        self::assertCount(1, $account['unsettled_trips']);
        self::assertSame(7, $account['unsettled_trips'][0]['viaje_id']);
        self::assertSame('Falta definir el reparto entre choferes', $account['unsettled_trips'][0]['motivo']);
    }

    public function testAssignmentWithoutEmployeeStillCountsAsAnotherDriver(): void
    {
        $actor = new ActorContext(1, 5, false, false, [], ['viajes.ver', 'viajes.liquidacion_chofer.ver'], [10]);
        $this->database->table('empleados')->insert([
            'id' => 13, 'empresa_id' => 5, 'nombre' => 'Carla', 'apellido' => 'Costa',
            'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null,
        ]);
        $this->database->table('viajes_operativos')->insert([
            'id' => 8, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 8, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-11-12 08:00:00', 'fecha_regreso_planificada' => '2026-11-13 18:00:00',
            'fecha_salida_real' => '2026-11-12 09:00:00', 'fecha_regreso_real' => '2026-11-13 17:00:00',
            'km_salida' => 1000, 'km_regreso' => 1100, 'observaciones' => null, 'motivo_cancelacion' => null,
            'created_at' => '2026-11-12 08:00:00',
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 9, 'viaje_id' => 8, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 13, 'desde' => '2026-11-12 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 10.0],
            ['id' => 10, 'viaje_id' => 8, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => null, 'desde' => '2026-11-12 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 10.0],
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 8, 'viaje_id' => 8, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
            'origen' => 'A', 'destino' => 'B', 'flete_liquidacion_ars' => 1000.0, 'anulado_at' => null,
        ]);

        $detail = (new GetOperationalTrip(new CodeIgniterOperationalTripReadModel($this->database)))->execute($actor, 8);
        $account = (new GetDriverAccount(new CodeIgniterDriverAccountReadModel($this->database)))->execute($actor, 13);

        self::assertNull($detail['settlement']);
        self::assertSame(0.0, $account['current_balance_ars']);
        self::assertCount(1, $account['unsettled_trips']);
        self::assertSame(8, $account['unsettled_trips'][0]['viaje_id']);
        self::assertSame('Falta definir el reparto entre choferes', $account['unsettled_trips'][0]['motivo']);
    }

    private function seedTrip(): void
    {
        $this->database->table('empresas')->insert(['id' => 5, 'razon_social' => 'TSA S.A.', 'nombre_fantasia' => 'TSA']);
        $this->database->table('sucursales')->insert(['id' => 10, 'empresa_id' => 5, 'codigo' => 'AR', 'nombre' => 'Argentina', 'estado' => 1, 'deleted_at' => null]);
        $this->database->table('tipos_equipo')->insert(['id' => 1, 'nombre' => 'Camión']);
        $this->database->table('equipos')->insert([
            'id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1,
            'codigo' => 'T01', 'patente' => 'AA111AA', 'km_actual' => 1000, 'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->database->table('empleados')->insert(['id' => 11, 'empresa_id' => 5, 'nombre' => 'Ana', 'apellido' => 'Alvarez', 'activo' => 1, 'fecha_baja' => null, 'deleted_at' => null]);
        $this->database->table('clientes')->insert(['id' => 3, 'empresa_id' => 5, 'origen' => 'BACKUP_TRANSPORTE', 'codigo_origen' => '1', 'nombre' => 'Cliente Sur', 'activo' => 1, 'deleted_at' => null]);
        $this->database->table('viajes_porcentajes_liquidacion_chofer')->insert([
            'id' => 1, 'empresa_id' => 5, 'empleado_id' => 11, 'porcentaje' => 10.0,
            'vigente_desde' => '2026-01-01', 'vigente_hasta' => null, 'activo' => 1,
        ]);
        $this->database->table('viaje_operativo_liquidaciones')->insert([
            'id' => 99, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 1, 'empleado_id' => 11,
            'fecha_pago' => '2026-11-06 10:00:00', 'comision_ars' => 1, 'otros_haberes_ars' => 0,
            'gastos_chofer_ars' => 0, 'anticipos_ars' => 0, 'caja_ars' => 0, 'total_ars' => 1,
            'medio_pago_id' => null, 'comprobante' => null, 'observaciones' => null, 'pagado_por' => 1,
            'created_at' => null, 'updated_at' => null, 'anulado_at' => '2026-11-07 10:00:00',
            'anulado_por' => 1, 'motivo_anulacion' => 'Prueba',
        ]);
        $this->database->table('viajes_operativos')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 42, 'estado' => 'FINALIZADO',
            'fecha_salida_planificada' => '2026-11-01 08:00:00', 'fecha_regreso_planificada' => '2026-11-05 18:00:00',
            'fecha_salida_real' => '2026-11-01 09:00:00', 'fecha_regreso_real' => '2026-11-05 17:00:00',
            'km_salida' => 1000, 'km_regreso' => 2000, 'observaciones' => null, 'motivo_cancelacion' => null,
            'created_at' => '2026-11-01 08:00:00',
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 7, 'empleado_id' => null, 'desde' => '2026-11-01 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11, 'desde' => '2026-11-01 09:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => null],
        ]);
        $this->database->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'km' => 320, 'toneladas' => null, 'moneda' => 'ARS', 'cotizacion' => 1, 'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1, 'modo_liquidacion' => 'MONTO_ACORDADO', 'toneladas_liquidacion' => null, 'precio_unitario_liquidacion' => null, 'flete_facturacion' => 2000000, 'flete_facturacion_ars' => 2000000, 'flete_liquidacion' => 1500000, 'flete_liquidacion_ars' => 1500000, 'fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-05', 'observaciones' => null, 'anulado_at' => null, 'anulado_por' => null, 'motivo_anulacion' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2, 'cliente_id' => 3, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'km' => 600, 'toneladas' => null, 'moneda' => 'ARS', 'cotizacion' => 1, 'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1, 'modo_liquidacion' => 'MONTO_ACORDADO', 'toneladas_liquidacion' => null, 'precio_unitario_liquidacion' => null, 'flete_facturacion' => 1000000, 'flete_facturacion_ars' => 1000000, 'flete_liquidacion' => 500000, 'flete_liquidacion_ars' => 500000, 'fecha_inicio' => '2026-11-05', 'fecha_fin' => '2026-11-05', 'observaciones' => null, 'anulado_at' => null, 'anulado_por' => null, 'motivo_anulacion' => null],
        ]);
        $this->database->table('viaje_operativo_gastos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'tramo_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'categoria_id' => null, 'concepto_id' => null, 'cantidad' => 1, 'importe_unitario' => null, 'fecha' => '2026-11-01 12:00:00', 'importe' => 15000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 15000, 'medio_pago_id' => null, 'pagado_de_caja' => 0, 'pagado_por' => 'CHOFER', 'comprobante' => null, 'observaciones' => null, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'tramo_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'categoria_id' => null, 'concepto_id' => null, 'cantidad' => 1, 'importe_unitario' => null, 'fecha' => '2026-11-01 13:00:00', 'importe' => 30000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 30000, 'medio_pago_id' => null, 'pagado_de_caja' => 1, 'pagado_por' => 'CAJA', 'comprobante' => null, 'observaciones' => null, 'deleted_at' => null],
            ['id' => 3, 'viaje_id' => 1, 'tramo_id' => null, 'empresa_id' => 5, 'sucursal_id' => 10, 'categoria_id' => null, 'concepto_id' => null, 'cantidad' => 1, 'importe_unitario' => null, 'fecha' => '2026-11-01 14:00:00', 'importe' => 50000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 50000, 'medio_pago_id' => null, 'pagado_de_caja' => 0, 'pagado_por' => 'EMPRESA', 'comprobante' => null, 'observaciones' => null, 'deleted_at' => null],
        ]);
        $this->database->table('viaje_operativo_caja_movimientos')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'CAJA_INICIAL', 'fecha' => '2026-11-01 08:00:00', 'importe' => 50000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 50000, 'observaciones' => null, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'RETIRO', 'fecha' => '2026-11-02 08:00:00', 'importe' => 100000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 100000, 'observaciones' => null, 'deleted_at' => null],
            ['id' => 3, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo' => 'DEVOLUCION', 'fecha' => '2026-11-03 08:00:00', 'importe' => 5000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 5000, 'observaciones' => null, 'deleted_at' => null],
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 11, 'concepto_id' => null, 'diario_bordo_id' => null, 'cantidad' => 1, 'importe_unitario' => null, 'fecha' => '2026-11-02', 'concepto' => 'Estadía', 'importe' => 20000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 20000, 'observaciones' => null, 'deleted_at' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 99, 'concepto_id' => null, 'diario_bordo_id' => null, 'cantidad' => 1, 'importe_unitario' => null, 'fecha' => '2026-11-02', 'concepto' => 'Otro chofer', 'importe' => 9000, 'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 9000, 'observaciones' => null, 'deleted_at' => null],
        ]);
    }

    private function createSchema(): void
    {
        $queries = [
            'CREATE TABLE empresas (id INT PRIMARY KEY, razon_social VARCHAR(200), nombre_fantasia VARCHAR(200))',
            'CREATE TABLE sucursales (id INT PRIMARY KEY, empresa_id INT, codigo VARCHAR(20), nombre VARCHAR(120), estado TINYINT(1), deleted_at DATETIME NULL)',
            'CREATE TABLE tipos_equipo (id INT PRIMARY KEY, nombre VARCHAR(80))',
            'CREATE TABLE equipos (id INT PRIMARY KEY, empresa_id INT, sucursal_id INT, tipo_equipo_id INT, codigo VARCHAR(40), patente VARCHAR(20), km_actual INT NULL, estado VARCHAR(20) DEFAULT \'ACTIVO\', deleted_at DATETIME NULL)',
            'CREATE TABLE empleados (id INT PRIMARY KEY, empresa_id INT, nombre VARCHAR(100), apellido VARCHAR(100), documento VARCHAR(30) NULL, legajo VARCHAR(50) NULL, activo TINYINT(1) DEFAULT 1, fecha_baja DATE NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE clientes (id INT PRIMARY KEY, empresa_id INT, origen VARCHAR(80) NOT NULL DEFAULT \'BACKUP_TRANSPORTE\', codigo_origen VARCHAR(40) NULL, nombre VARCHAR(160), activo TINYINT(1), deleted_at DATETIME NULL)',
            'CREATE TABLE viajes_domicilios_clientes (id INT PRIMARY KEY, empresa_id INT, cliente_id INT, alias VARCHAR(100), calle VARCHAR(180), localidad VARCHAR(120))',
            'CREATE TABLE viajes_unidades_carga (id INT PRIMARY KEY, nombre VARCHAR(100), simbolo VARCHAR(20))',
            'CREATE TABLE viajes_operativos (id INT PRIMARY KEY, empresa_id INT, sucursal_id INT, numero INT, estado VARCHAR(20), fecha_salida_planificada DATETIME, fecha_regreso_planificada DATETIME NULL, fecha_salida_real DATETIME NULL, fecha_regreso_real DATETIME NULL, km_salida INT NULL, km_regreso INT NULL, observaciones VARCHAR(1000) NULL, motivo_cancelacion VARCHAR(500) NULL, created_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_asignaciones (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, rol VARCHAR(20), equipo_id INT NULL, empleado_id INT NULL, desde DATETIME, hasta DATETIME NULL, motivo VARCHAR(300) NULL, porcentaje_liquidacion DECIMAL(5,2) NULL)',
            'CREATE TABLE viaje_operativo_paradas (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, orden INT, tipo VARCHAR(20), cliente_id INT NULL, domicilio_id INT NULL, ubicacion VARCHAR(200), fecha_estimada DATETIME NULL, fecha_real DATETIME NULL, descripcion_carga VARCHAR(300) NULL, cantidad DECIMAL(14,2) NULL, unidad_carga_id INT NULL, observaciones VARCHAR(500) NULL)',
            'CREATE TABLE viaje_operativo_combustible (id INT PRIMARY KEY, viaje_id INT, tramo_id INT NULL, empresa_id INT, sucursal_id INT, fecha DATETIME, litros DECIMAL(14,2), destino VARCHAR(20) NOT NULL DEFAULT \'TRACTOR\', importe DECIMAL(18,4) NULL, moneda CHAR(3), cotizacion DECIMAL(18,6), importe_ars DECIMAL(18,4) NULL, kilometraje INT NULL, estacion VARCHAR(120) NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_gastos (id INT PRIMARY KEY, viaje_id INT, tramo_id INT NULL, empresa_id INT, sucursal_id INT, categoria_id INT NULL, concepto_id INT NULL, cantidad DECIMAL(10,2) DEFAULT 1, importe_unitario DECIMAL(18,4) NULL, fecha DATETIME, importe DECIMAL(18,4), moneda CHAR(3), cotizacion DECIMAL(18,6), importe_ars DECIMAL(18,4), medio_pago_id INT NULL, pagado_de_caja TINYINT(1), pagado_por VARCHAR(20) NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_otros_haberes (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, empleado_id INT, concepto_id INT NULL, diario_bordo_id INT NULL, cantidad DECIMAL(10,2) DEFAULT 1, importe_unitario DECIMAL(18,4) NULL, fecha DATE, concepto VARCHAR(120), importe DECIMAL(18,4), moneda CHAR(3), cotizacion DECIMAL(18,6), importe_ars DECIMAL(18,4), observaciones VARCHAR(500) NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_diario_bordo (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, empleado_id INT, concepto_id INT, tipo VARCHAR(20), orden INT, ubicacion VARCHAR(200), llegada DATETIME, salida DATETIME NULL, horas_libres INT DEFAULT 48, dias_calculados DECIMAL(10,2) NULL, dias_ajustados DECIMAL(10,2) NULL, motivo_ajuste VARCHAR(300) NULL, observaciones VARCHAR(500) NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE viaje_operativo_tramos (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, orden INT, codigo_origen_destino INT NULL, localidad_origen_id INT NULL, localidad_destino_id INT NULL, cliente_id INT NULL, origen VARCHAR(200), destino VARCHAR(200), km DECIMAL(14,2) NULL, toneladas DECIMAL(14,2) NULL, moneda CHAR(3), cotizacion DECIMAL(18,6), moneda_liquidacion CHAR(3) NULL, cotizacion_liquidacion DECIMAL(18,6) NULL, modo_liquidacion VARCHAR(20) NULL, toneladas_liquidacion DECIMAL(14,3) NULL, precio_unitario_liquidacion DECIMAL(18,4) NULL, flete_facturacion DECIMAL(18,4), flete_facturacion_ars DECIMAL(18,4), flete_liquidacion DECIMAL(18,4), flete_liquidacion_ars DECIMAL(18,4), fecha_inicio DATE NULL, fecha_fin DATE NULL, observaciones VARCHAR(500) NULL, anulado_at DATETIME NULL, anulado_por INT NULL, motivo_anulacion VARCHAR(500) NULL)',
            'CREATE TABLE usuarios (id INT PRIMARY KEY, nombre VARCHAR(100))',
            'CREATE TABLE viaje_operativo_liquidaciones (id INT PRIMARY KEY, empresa_id INT, sucursal_id INT, viaje_id INT, empleado_id INT, fecha_pago DATETIME, comision_ars DECIMAL(18,4) DEFAULT 0, otros_haberes_ars DECIMAL(18,4) DEFAULT 0, gastos_chofer_ars DECIMAL(18,4) DEFAULT 0, anticipos_ars DECIMAL(18,4) DEFAULT 0, caja_ars DECIMAL(18,4) DEFAULT 0, total_ars DECIMAL(18,4) DEFAULT 0, medio_pago_id INT NULL, comprobante VARCHAR(80) NULL, observaciones VARCHAR(500) NULL, pagado_por INT, created_at DATETIME NULL, updated_at DATETIME NULL, anulado_at DATETIME NULL, anulado_por INT NULL, motivo_anulacion VARCHAR(500) NULL)',
            'CREATE TABLE viaje_operativo_caja_movimientos (id INT PRIMARY KEY, viaje_id INT, empresa_id INT, sucursal_id INT, tipo VARCHAR(20), fecha DATETIME, importe DECIMAL(18,4), moneda CHAR(3), cotizacion DECIMAL(18,6), importe_ars DECIMAL(18,4), observaciones VARCHAR(500) NULL, deleted_at DATETIME NULL)',
            'CREATE TABLE viajes_categorias_gasto (id INT PRIMARY KEY, empresa_id INT, nombre VARCHAR(120), activo TINYINT(1))',
            'CREATE TABLE viajes_conceptos (id INT PRIMARY KEY, empresa_id INT, nombre VARCHAR(120), categoria VARCHAR(20), unidad VARCHAR(20), importe_unitario DECIMAL(18,4), moneda CHAR(3), permite_editar_importe TINYINT(1), activo TINYINT(1))',
            'CREATE TABLE viajes_porcentajes_liquidacion_chofer (id INT PRIMARY KEY, empresa_id INT, empleado_id INT, porcentaje DECIMAL(5,2), vigente_desde DATE, vigente_hasta DATE NULL, activo TINYINT(1))',
            'CREATE TABLE viajes_porcentaje_liquidacion_defecto (id INT PRIMARY KEY, empresa_id INT, porcentaje DECIMAL(5,2), created_at DATETIME NULL, updated_at DATETIME NULL, created_by INT NULL, updated_by INT NULL)',
            'CREATE TABLE viajes_medios_pago (id INT PRIMARY KEY, empresa_id INT, nombre VARCHAR(100), activo TINYINT(1))',
            'CREATE TABLE viajes_monedas (codigo CHAR(3) PRIMARY KEY, nombre VARCHAR(100), activo TINYINT(1))',
            'CREATE TABLE viajes_cotizaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INT, moneda CHAR(3), cotizacion DECIMAL(18,6))',
        ];
        foreach ($queries as $sql) {
            $this->database->query($sql);
        }
    }
}
