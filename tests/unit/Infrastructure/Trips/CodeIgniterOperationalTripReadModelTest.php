<?php

declare(strict_types=1);

use App\Application\Trips\OperationalTripFilters;
use App\Infrastructure\Trips\CodeIgniterOperationalTripReadModel;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

final class CodeIgniterOperationalTripReadModelTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La regresión del listado de viajes requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $this->database->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT, nombre_fantasia TEXT)');
        $this->database->query('CREATE TABLE sucursales (id INTEGER PRIMARY KEY, empresa_id INTEGER, codigo TEXT, nombre TEXT, estado INTEGER, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE tipos_equipo (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE equipos (id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, tipo_equipo_id INTEGER, codigo TEXT, patente TEXT, km_actual INTEGER NULL, estado TEXT DEFAULT \'ACTIVO\', deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE empleados (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, apellido TEXT, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER, origen VARCHAR(80) NOT NULL DEFAULT \'BACKUP_TRANSPORTE\', codigo_origen TEXT, nombre TEXT, activo INTEGER, deleted_at TEXT NULL)');
        $this->database->query('CREATE TABLE viajes_domicilios_clientes (id INTEGER PRIMARY KEY, empresa_id INTEGER, cliente_id INTEGER, alias TEXT, calle TEXT, localidad TEXT)');
        $this->database->query('CREATE TABLE viajes_unidades_carga (id INTEGER PRIMARY KEY, nombre TEXT, simbolo TEXT)');
        $this->database->query('CREATE TABLE viajes_operativos (
            id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, numero INTEGER, estado TEXT,
            fecha_salida_planificada TEXT, fecha_regreso_planificada TEXT, fecha_salida_real TEXT NULL,
            fecha_regreso_real TEXT NULL, km_salida INTEGER NULL, km_regreso INTEGER NULL,
            observaciones TEXT NULL, motivo_cancelacion TEXT NULL, created_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_asignaciones (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, rol TEXT,
            equipo_id INTEGER NULL, empleado_id INTEGER NULL, desde TEXT, hasta TEXT NULL, motivo TEXT NULL,
            porcentaje_liquidacion REAL NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_paradas (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, orden INTEGER,
            tipo TEXT, cliente_id INTEGER NULL, domicilio_id INTEGER NULL, ubicacion TEXT,
            fecha_estimada TEXT NULL, fecha_real TEXT NULL, descripcion_carga TEXT NULL, cantidad REAL NULL,
            unidad_carga_id INTEGER NULL, observaciones TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_combustible (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, tramo_id INTEGER NULL, empresa_id INTEGER, sucursal_id INTEGER, fecha TEXT,
            litros REAL, destino TEXT NOT NULL DEFAULT \'TRACTOR\', importe REAL, moneda TEXT, cotizacion REAL, importe_ars REAL, kilometraje INTEGER NULL,
            estacion TEXT NULL, comprobante TEXT NULL, observaciones TEXT NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_gastos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, tramo_id INTEGER NULL, empresa_id INTEGER, sucursal_id INTEGER, categoria_id INTEGER NULL,
            concepto_id INTEGER NULL, cantidad REAL DEFAULT 1, importe_unitario REAL NULL,
            fecha TEXT, importe REAL, moneda TEXT, cotizacion REAL, importe_ars REAL, medio_pago_id INTEGER NULL,
            pagado_de_caja INTEGER, pagado_por TEXT NULL, comprobante TEXT NULL, observaciones TEXT NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_otros_haberes (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, empleado_id INTEGER,
            concepto_id INTEGER NULL, diario_bordo_id INTEGER NULL, cantidad REAL DEFAULT 1, importe_unitario REAL NULL,
            fecha TEXT, concepto TEXT, importe REAL, moneda TEXT, cotizacion REAL, importe_ars REAL, observaciones TEXT NULL,
            deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_diario_bordo (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER,
            empleado_id INTEGER, concepto_id INTEGER, tipo TEXT, orden INTEGER, ubicacion TEXT,
            llegada TEXT, salida TEXT NULL, horas_libres INTEGER DEFAULT 48,
            dias_calculados REAL NULL, dias_ajustados REAL NULL, motivo_ajuste TEXT NULL,
            observaciones TEXT NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_tramos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, orden INTEGER,
            codigo_origen_destino INTEGER NULL, localidad_origen_id INTEGER NULL, localidad_destino_id INTEGER NULL,
            cliente_id INTEGER NULL, origen TEXT, destino TEXT, km REAL NULL, toneladas REAL NULL, moneda TEXT, cotizacion REAL,
            moneda_liquidacion TEXT NULL, cotizacion_liquidacion REAL NULL, modo_liquidacion TEXT NULL, toneladas_liquidacion REAL NULL, precio_unitario_liquidacion REAL NULL,
            flete_facturacion REAL, flete_facturacion_ars REAL, flete_liquidacion REAL, flete_liquidacion_ars REAL,
            fecha_inicio TEXT NULL, fecha_fin TEXT NULL, observaciones TEXT NULL, anulado_at TEXT NULL, anulado_por INTEGER NULL, motivo_anulacion TEXT NULL
        )');
        $this->database->query('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT)');
        $this->database->query('CREATE TABLE viaje_operativo_liquidaciones (
            id INTEGER PRIMARY KEY, empresa_id INTEGER, sucursal_id INTEGER, viaje_id INTEGER, empleado_id INTEGER,
            fecha_pago TEXT, comision_ars REAL DEFAULT 0, otros_haberes_ars REAL DEFAULT 0,
            gastos_chofer_ars REAL DEFAULT 0, anticipos_ars REAL DEFAULT 0, caja_ars REAL DEFAULT 0,
            total_ars REAL DEFAULT 0, medio_pago_id INTEGER NULL, comprobante TEXT NULL,
            observaciones TEXT NULL, pagado_por INTEGER, created_at TEXT NULL, updated_at TEXT NULL,
            anulado_at TEXT NULL, anulado_por INTEGER NULL, motivo_anulacion TEXT NULL
        )');
        $this->database->query('CREATE TABLE viaje_operativo_caja_movimientos (
            id INTEGER PRIMARY KEY, viaje_id INTEGER, empresa_id INTEGER, sucursal_id INTEGER, tipo TEXT,
            fecha TEXT, importe REAL, moneda TEXT, cotizacion REAL, importe_ars REAL, observaciones TEXT NULL, deleted_at TEXT NULL
        )');
        $this->database->query('CREATE TABLE viajes_categorias_gasto (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE viajes_conceptos (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, categoria TEXT, unidad TEXT, importe_unitario REAL, moneda TEXT, permite_editar_importe INTEGER, activo INTEGER)');
        $this->database->query('CREATE TABLE viajes_porcentajes_liquidacion_chofer (id INTEGER PRIMARY KEY, empresa_id INTEGER, empleado_id INTEGER, porcentaje REAL, vigente_desde TEXT, vigente_hasta TEXT NULL, activo INTEGER)');
        $this->database->query('CREATE TABLE viajes_porcentaje_liquidacion_defecto (id INTEGER PRIMARY KEY, empresa_id INTEGER, porcentaje REAL, created_at TEXT NULL, updated_at TEXT NULL, created_by INTEGER NULL, updated_by INTEGER NULL)');
        $this->database->query('CREATE TABLE viajes_medios_pago (id INTEGER PRIMARY KEY, empresa_id INTEGER, nombre TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE viajes_monedas (codigo TEXT PRIMARY KEY, nombre TEXT, activo INTEGER)');
        $this->database->query('CREATE TABLE viajes_cotizaciones (id INTEGER PRIMARY KEY AUTOINCREMENT, empresa_id INTEGER, moneda TEXT, cotizacion REAL)');
        $this->database->table('viajes_conceptos')->insertBatch([
            ['id' => 9, 'empresa_id' => 5, 'nombre' => 'Estadía Sider', 'categoria' => 'HABER', 'unidad' => 'DIA', 'importe_unitario' => 50_000, 'moneda' => 'ARS', 'permite_editar_importe' => 0, 'activo' => 1],
            ['id' => 10, 'empresa_id' => 5, 'nombre' => 'Peaje', 'categoria' => 'GASTO', 'unidad' => 'UNIDAD', 'importe_unitario' => 1_000, 'moneda' => 'ARS', 'permite_editar_importe' => 1, 'activo' => 1],
        ]);
        $this->database->table('viajes_porcentajes_liquidacion_chofer')->insert([
            'id' => 1, 'empresa_id' => 5, 'empleado_id' => 11, 'porcentaje' => 14,
            'vigente_desde' => '2026-01-01', 'vigente_hasta' => null, 'activo' => 1,
        ]);

        $this->database->table('empresas')->insert(['id' => 5, 'razon_social' => 'Empresa de prueba S.A.', 'nombre_fantasia' => 'Empresa de prueba']);
        $this->database->table('sucursales')->insertBatch([
            ['id' => 10, 'empresa_id' => 5, 'codigo' => 'AR', 'nombre' => 'Argentina', 'estado' => 1, 'deleted_at' => null],
            ['id' => 20, 'empresa_id' => 5, 'codigo' => 'BR', 'nombre' => 'Brasil', 'estado' => 1, 'deleted_at' => null],
        ]);
        $this->database->table('tipos_equipo')->insertBatch([
            ['id' => 1, 'nombre' => 'Camión'],
            ['id' => 2, 'nombre' => 'Acoplado'],
        ]);
        $this->database->table('equipos')->insertBatch([
            ['id' => 7, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1, 'codigo' => 'T01', 'patente' => 'AA111AA', 'estado' => 'ACTIVO', 'deleted_at' => null],
            ['id' => 9, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 2, 'codigo' => 'A01', 'patente' => 'AC222AC', 'estado' => 'ACTIVO', 'deleted_at' => null],
            // Unidad dada de baja: se ofrece igual, porque el filtro sirve para
            // consultar la historia de una patente y sus viajes siguen vigentes.
            ['id' => 21, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1, 'codigo' => 'T09', 'patente' => 'BA999BA', 'estado' => 'BAJA', 'deleted_at' => null],
            // Baja lógica: no se ofrece.
            ['id' => 22, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1, 'codigo' => 'T10', 'patente' => 'EL999EL', 'estado' => 'ACTIVO', 'deleted_at' => '2026-01-01 00:00:00'],
            // Sin patente: no se ofrece.
            ['id' => 23, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1, 'codigo' => 'T11', 'patente' => null, 'estado' => 'ACTIVO', 'deleted_at' => null],
            // Otra sucursal: se ofrece igual, porque el combo no acota por
            // sucursal (el listado de viajes ya está acotado).
            ['id' => 24, 'empresa_id' => 5, 'sucursal_id' => 20, 'tipo_equipo_id' => 1, 'codigo' => 'T12', 'patente' => 'BR111BR', 'estado' => 'ACTIVO', 'deleted_at' => null],
        ]);
        $this->database->table('empleados')->insert(['id' => 11, 'empresa_id' => 5, 'nombre' => 'Juan', 'apellido' => 'Pérez', 'deleted_at' => null]);
        $this->database->table('clientes')->insert(['id' => 3, 'empresa_id' => 5, 'codigo_origen' => '324', 'nombre' => 'Cliente Sur', 'activo' => 1, 'deleted_at' => null]);
        $this->database->table('viajes_domicilios_clientes')->insert(['id' => 4, 'empresa_id' => 5, 'cliente_id' => 3, 'alias' => 'Planta', 'calle' => 'Ruta 9', 'localidad' => 'Rosario']);
        $this->database->table('viajes_unidades_carga')->insert(['id' => 2, 'nombre' => 'Tonelada', 'simbolo' => 'tn']);
        $this->database->table('viajes_operativos')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 42, 'estado' => 'PLANIFICADO',
            'fecha_salida_planificada' => '2026-10-20 08:00:00', 'fecha_regreso_planificada' => '2026-10-21 18:00:00',
            'fecha_salida_real' => null, 'fecha_regreso_real' => null, 'km_salida' => null, 'km_regreso' => null,
            'observaciones' => 'Carga programada', 'motivo_cancelacion' => null, 'created_at' => '2026-10-19 10:00:00',
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 7, 'empleado_id' => null, 'desde' => '2026-10-20 08:00:00', 'hasta' => '2026-10-21 18:00:00', 'motivo' => null, 'porcentaje_liquidacion' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'ACOPLADO', 'equipo_id' => 9, 'empleado_id' => null, 'desde' => '2026-10-20 08:00:00', 'hasta' => '2026-10-21 18:00:00', 'motivo' => null, 'porcentaje_liquidacion' => null],
            ['id' => 3, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11, 'desde' => '2026-10-20 08:00:00', 'hasta' => '2026-10-21 18:00:00', 'motivo' => null, 'porcentaje_liquidacion' => 14.0],
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
            'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'km' => 320,
            'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => 1_000_000,
            'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1,
            'flete_facturacion_ars' => 1_000_000, 'flete_liquidacion' => 800_000,
            'flete_liquidacion_ars' => 800_000, 'fecha_inicio' => '2026-10-20', 'fecha_fin' => '2026-10-21', 'observaciones' => null,
        ]);
        $this->database->table('viaje_operativo_gastos')->insert([
            'id' => 1, 'viaje_id' => 1, 'tramo_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10,
            'categoria_id' => null, 'concepto_id' => 10, 'cantidad' => 2, 'importe_unitario' => 1_000,
            'fecha' => '2026-10-20 12:00:00', 'importe' => 50_000,
            'moneda' => 'ARS', 'cotizacion' => 1, 'importe_ars' => 50_000, 'medio_pago_id' => null,
            'pagado_de_caja' => 0, 'pagado_por' => 'CHOFER', 'comprobante' => null, 'observaciones' => null,
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insert([
            'id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 11,
            'concepto_id' => 9, 'diario_bordo_id' => null, 'cantidad' => 1.5, 'importe_unitario' => 50_000,
            'fecha' => '2026-10-20', 'concepto' => 'Espera', 'importe' => 75_000, 'moneda' => 'ARS',
            'cotizacion' => 1, 'importe_ars' => 75_000, 'observaciones' => null,
        ]);
        $this->database->table('viaje_operativo_diario_bordo')->insert([
            'id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 11,
            'concepto_id' => 9, 'tipo' => 'FRONTERA', 'orden' => 1, 'ubicacion' => 'Frontera Brasil',
            'llegada' => '2026-10-17 00:00:00', 'salida' => '2026-10-23 00:00:00', 'horas_libres' => 48,
            'dias_calculados' => 4, 'dias_ajustados' => null, 'motivo_ajuste' => null, 'observaciones' => null,
            'deleted_at' => null,
        ]);
        $this->database->table('viaje_operativo_otros_haberes')->insert([
            'id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'empleado_id' => 11,
            'concepto_id' => 9, 'diario_bordo_id' => 1, 'cantidad' => 4, 'importe_unitario' => 50_000,
            'fecha' => '2026-10-23', 'concepto' => 'Estadía Sider', 'importe' => 200_000, 'moneda' => 'ARS',
            'cotizacion' => 1, 'importe_ars' => 200_000, 'observaciones' => null,
        ]);
        $this->database->table('viaje_operativo_paradas')->insertBatch([
            ['id' => 1, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1, 'tipo' => 'CARGA', 'cliente_id' => 3, 'domicilio_id' => 4, 'ubicacion' => 'Rosario', 'fecha_estimada' => '2026-10-20 08:30:00', 'fecha_real' => null, 'descripcion_carga' => 'Soja', 'cantidad' => 30, 'unidad_carga_id' => 2, 'observaciones' => null],
            ['id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2, 'tipo' => 'DESCARGA', 'cliente_id' => 3, 'domicilio_id' => null, 'ubicacion' => 'Córdoba', 'fecha_estimada' => null, 'fecha_real' => null, 'descripcion_carga' => null, 'cantidad' => null, 'unidad_carga_id' => null, 'observaciones' => null],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testCancelledLegsLeaveTheTotalsAndTheRouteButStayVisibleApart(): void
    {
        $this->database->table('usuarios')->insert(['id' => 4, 'nombre' => 'Camila Kunrath']);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2,
            'cliente_id' => 3, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'km' => 600,
            'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => 500_000, 'flete_facturacion_ars' => 500_000,
            'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1, 'flete_liquidacion' => 400_000, 'flete_liquidacion_ars' => 400_000,
            'fecha_inicio' => '2026-10-21', 'fecha_fin' => null, 'observaciones' => null,
            'anulado_at' => '2026-10-22 10:00:00', 'anulado_por' => 4, 'motivo_anulacion' => 'Cargado dos veces',
        ]);
        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        $detail = $readModel->find(5, [10], 1);
        self::assertSame([1], array_column($detail['legs'], 'id'));
        self::assertCount(1, $detail['cancelled_legs']);
        self::assertSame(2, $detail['cancelled_legs'][0]['orden']);
        self::assertSame('Cargado dos veces', $detail['cancelled_legs'][0]['motivo_anulacion']);
        self::assertSame('Camila Kunrath', $detail['cancelled_legs'][0]['anulado_por']);

        // El listado no cuenta el tramo anulado: el recorrido sigue cerrado.
        $trip = $readModel->list(5, [10], new OperationalTripFilters(), 1, 20)['items'][0];
        self::assertSame(1, $trip['tramos']);
        self::assertSame('Córdoba', $trip['destino']);
        self::assertTrue($trip['recorrido_cerrado']);
    }

    public function testElViajeExponeElPorcentajePorDefectoDeLaEmpresa(): void
    {
        $this->database->table('viajes_porcentaje_liquidacion_defecto')->insert([
            'id' => 1, 'empresa_id' => 5, 'porcentaje' => 14,
            'created_at' => '2026-11-24 10:00:00', 'updated_at' => '2026-11-24 10:00:00',
            'created_by' => 1, 'updated_by' => 1,
        ]);

        $detail = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);

        self::assertNotNull($detail);
        self::assertSame(14.0, $detail['company_default_percentage']);
    }

    public function testSinPorcentajePorDefectoElViajeLoDevuelveEnNull(): void
    {
        $detail = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);

        self::assertNotNull($detail);
        self::assertNull($detail['company_default_percentage']);
    }

    public function testListShowsRouteEquipmentDriversAndStatus(): void
    {
        $payload = (new CodeIgniterOperationalTripReadModel($this->database))
            ->list(5, [10], new OperationalTripFilters(), 1, 20);

        self::assertSame(1, $payload['total']);
        $trip = $payload['items'][0];
        self::assertSame(42, $trip['numero']);
        self::assertSame('Planificado', $trip['estado_label']);
        self::assertSame('AA111AA · T01', $trip['tractor']);
        self::assertSame('AC222AC · A01', $trip['acoplado']);
        self::assertSame(['Juan Pérez'], $trip['choferes']);
        self::assertSame('Rosario', $trip['origen']);
        self::assertSame('Córdoba', $trip['destino']);
        self::assertSame(2, $trip['paradas']);
        // El recorrido sale de los tramos, que son obligatorios.
        self::assertSame(1, $trip['tramos']);
    }

    public function testListRespectsBranchScopeAndSearch(): void
    {
        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        self::assertSame(0, $readModel->list(5, [20], new OperationalTripFilters(), 1, 20)['total']);
        self::assertSame(1, $readModel->list(5, null, new OperationalTripFilters(search: '42'), 1, 20)['total']);
        self::assertSame(0, $readModel->list(5, null, new OperationalTripFilters(status: 'EN_CURSO'), 1, 20)['total']);
    }

    public function testTheListRouteComesFromTheLegsEvenWithoutStops(): void
    {
        // Sin paradas registradas, el recorrido del listado sale de los tramos.
        $this->database->table('viaje_operativo_paradas')->where('viaje_id >', 0)->delete();

        $payload = (new CodeIgniterOperationalTripReadModel($this->database))
            ->list(5, [10], new OperationalTripFilters(), 1, 20);

        $trip = $payload['items'][0];
        self::assertSame('Rosario', $trip['origen']);
        self::assertSame('Córdoba', $trip['destino']);
        self::assertSame(0, $trip['paradas']);
        self::assertSame(1, $trip['tramos']);
    }

    public function testListFiltersByPlate(): void
    {
        $this->seedSecondTrip();

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        $porTractor = $readModel->list(5, null, new OperationalTripFilters(plate: 'AA111'), 1, 20);
        self::assertSame(1, $porTractor['total']);
        self::assertSame(42, $porTractor['items'][0]['numero']);

        // Sin distinguir mayusculas y con coincidencia parcial.
        $parcial = $readModel->list(5, null, new OperationalTripFilters(plate: 'zz9'), 1, 20);
        self::assertSame(1, $parcial['total']);
        self::assertSame(77, $parcial['items'][0]['numero']);

        // El segundo viaje lleva el semirremolque: tambien aparece.
        $porAcoplado = $readModel->list(5, null, new OperationalTripFilters(plate: 'AC222'), 1, 20);
        self::assertSame(1, $porAcoplado['total']);
        self::assertSame(42, $porAcoplado['items'][0]['numero']);

        self::assertSame(0, $readModel->list(5, null, new OperationalTripFilters(plate: 'NO EXISTE'), 1, 20)['total']);
    }

    public function testListCanBeOrderedFromOldestToNewest(): void
    {
        $this->seedSecondTrip();

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        $recientes = $readModel->list(5, null, new OperationalTripFilters(), 1, 20);
        self::assertSame(77, $recientes['items'][0]['numero']);

        $antiguos = $readModel->list(5, null, new OperationalTripFilters(order: 'asc'), 1, 20);
        self::assertSame(42, $antiguos['items'][0]['numero']);
    }

    public function testPagesCoverEveryTripOnceEvenWithTheSameDepartureDate(): void
    {
        // 27 viajes, todos con la misma fecha de salida: el desempate por id
        // es lo único que evita repetir o saltear viajes entre páginas (#532).
        for ($id = 100; $id < 127; $id++) {
            $this->database->table('viajes_operativos')->insert([
                'id' => $id, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => $id, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-09-01 08:00:00', 'fecha_regreso_planificada' => null,
                'fecha_salida_real' => '2026-09-01 08:00:00', 'fecha_regreso_real' => '2026-09-02 08:00:00',
                'km_salida' => 1000, 'km_regreso' => 1200, 'observaciones' => 'lote paginado', 'motivo_cancelacion' => null,
                'created_at' => '2026-09-01 07:00:00',
            ]);
        }
        $readModel = new CodeIgniterOperationalTripReadModel($this->database);
        $filters = new OperationalTripFilters(search: 'lote paginado');

        $seen = [];
        foreach ([1, 2, 3] as $page) {
            $result = $readModel->list(5, null, $filters, $page, 10);
            self::assertSame(27, $result['total']);
            foreach ($result['items'] as $item) {
                $seen[] = $item['numero'];
            }
        }

        self::assertCount(27, $seen);
        self::assertSame(range(126, 100), $seen);
        self::assertSame([], $readModel->list(5, null, $filters, 4, 10)['items']);
    }

    public function testListFiltersTheTripsWaitingToBeClosed(): void
    {
        $this->seedSecondTrip();
        // El segundo viaje sigue en curso con un tramo sin cerrar.
        $this->database->table('viaje_operativo_tramos')
            ->where('viaje_id', 2)
            ->update(['fecha_fin' => null]);

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        $pendientes = $readModel->list(5, null, new OperationalTripFilters(status: OperationalTripFilters::PENDIENTE_CIERRE), 1, 20);
        self::assertSame(0, $pendientes['total']);

        // Si el ultimo tramo tiene fecha de fin, el viaje queda esperando el cierre.
        $this->database->table('viaje_operativo_tramos')
            ->where('viaje_id', 2)
            ->update(['fecha_fin' => '2026-10-30']);

        $pendientes = $readModel->list(5, null, new OperationalTripFilters(status: OperationalTripFilters::PENDIENTE_CIERRE), 1, 20);
        self::assertSame(1, $pendientes['total']);
        self::assertSame(77, $pendientes['items'][0]['numero']);
    }

    public function testTheListMarksTheTripsWhoseRouteIsClosed(): void
    {
        $this->seedSecondTrip();
        $this->database->table('viaje_operativo_tramos')
            ->where('viaje_id', 2)
            ->update(['fecha_fin' => null]);

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        $items = $readModel->list(5, null, new OperationalTripFilters(), 1, 20)['items'];
        $porNumero = [];
        foreach ($items as $item) {
            $porNumero[$item['numero']] = $item;
        }

        self::assertTrue($porNumero[42]['recorrido_cerrado']);
        self::assertSame(1, $porNumero[42]['tramos_cerrados']);
        self::assertSame('2026-10-21', substr((string) $porNumero[42]['fecha_fin_ultimo'], 0, 10));
        self::assertFalse($porNumero[77]['recorrido_cerrado']);
        self::assertSame(0, $porNumero[77]['tramos_cerrados']);
    }

    public function testDriverOptionsListsDriversOfTripsInScopeOrderedBySurname(): void
    {
        $this->database->table('empleados')->insertBatch([
            ['id' => 12, 'empresa_id' => 5, 'nombre' => 'Ana', 'apellido' => 'Gómez', 'deleted_at' => null],
            ['id' => 13, 'empresa_id' => 5, 'nombre' => 'Zoe', 'apellido' => 'Alvarez', 'deleted_at' => null],
            ['id' => 14, 'empresa_id' => 5, 'nombre' => 'Pedro', 'apellido' => 'Zamora', 'deleted_at' => null],
            ['id' => 99, 'empresa_id' => 6, 'nombre' => 'Otro', 'apellido' => 'García', 'deleted_at' => null],
        ]);
        $this->database->table('viajes_operativos')->insertBatch([
            ['id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 43, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-10-01 08:00:00'],
            ['id' => 3, 'empresa_id' => 5, 'sucursal_id' => 20, 'numero' => 44, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-10-02 08:00:00'],
            ['id' => 4, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 45, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-10-03 08:00:00'],
            ['id' => 5, 'empresa_id' => 6, 'sucursal_id' => 10, 'numero' => 46, 'estado' => 'FINALIZADO', 'fecha_salida_planificada' => '2026-10-04 08:00:00'],
        ]);
        $assignment = static fn (int $id, int $viajeId, int $empresaId, int $sucursalId, int $empleadoId): array => [
            'id' => $id, 'viaje_id' => $viajeId, 'empresa_id' => $empresaId, 'sucursal_id' => $sucursalId,
            'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => $empleadoId,
            'desde' => '2026-10-01 08:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => null,
        ];
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            $assignment(10, 2, 5, 10, 12),
            $assignment(11, 3, 5, 20, 13),
            $assignment(12, 4, 5, 10, 14),
            $assignment(13, 5, 6, 10, 99),
        ]);

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        // El viaje 1 de la sucursal 10 ya trae a Juan Pérez (11).
        self::assertSame([
            ['id' => 12, 'label' => 'Ana Gómez'],
            ['id' => 11, 'label' => 'Juan Pérez'],
            ['id' => 14, 'label' => 'Pedro Zamora'],
        ], $readModel->driverOptions(5, [10]));
        // Zoe maneja en la sucursal 20: fuera del alcance [10], adentro scope null.
        self::assertSame([['id' => 13, 'label' => 'Zoe Alvarez']], $readModel->driverOptions(5, [20]));
        self::assertSame([13, 12, 11, 14], array_column($readModel->driverOptions(5, null), 'id'));
        self::assertSame([], $readModel->driverOptions(5, []));
        // El chofer de la empresa 6 nunca aparece para la 5, y viceversa.
        self::assertSame([['id' => 99, 'label' => 'Otro García']], $readModel->driverOptions(6, null));
    }

    public function testEquipmentOptionsReturnsThePlatesOfTheFleet(): void
    {
        $options = (new CodeIgniterOperationalTripReadModel($this->database))->equipmentOptions(5, [10]);

        // `equipos.estado` es VARCHAR en producción ('ACTIVO' / 'BAJA'): un
        // filtro por estado numérico dejaría el combo sin opciones y el filtro
        // por patente sin poder aplicarse.
        self::assertSame(
            [
                ['value' => 'AA111AA', 'label' => 'AA111AA', 'hint' => 'T01'],
                ['value' => 'AC222AC', 'label' => 'AC222AC', 'hint' => 'A01'],
                ['value' => 'BA999BA', 'label' => 'BA999BA', 'hint' => 'T09'],
                ['value' => 'BR111BR', 'label' => 'BR111BR', 'hint' => 'T12'],
            ],
            $options
        );
    }

    public function testEquipmentOptionsIgnoresLogicalDeletionAndMissingPlates(): void
    {
        $options = (new CodeIgniterOperationalTripReadModel($this->database))->equipmentOptions(5, [10]);
        $values = array_column($options, 'value');

        self::assertNotContains('EL999EL', $values, 'Una unidad con baja lógica no se ofrece.');
        self::assertNotContains('', $values, 'Una unidad sin patente no se ofrece.');
        self::assertCount(4, $options);
    }

    /**
     * Segundo viaje: otra patente, en curso y con un tramo ya cerrado.
     */
    private function seedSecondTrip(): void
    {
        $this->database->table('equipos')->insert([
            'id' => 8, 'empresa_id' => 5, 'sucursal_id' => 10, 'tipo_equipo_id' => 1, 'codigo' => 'T02',
            'patente' => 'ZZ999ZZ', 'km_actual' => 500_000, 'estado' => 'ACTIVO', 'deleted_at' => null,
        ]);
        $this->database->table('viajes_operativos')->insert([
            'id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 77, 'estado' => 'EN_CURSO',
            'fecha_salida_planificada' => '2026-10-25 08:00:00', 'fecha_regreso_planificada' => '2026-10-30 18:00:00',
            'fecha_salida_real' => '2026-10-25 08:00:00', 'fecha_regreso_real' => null,
            'km_salida' => 500_000, 'km_regreso' => null, 'observaciones' => null, 'motivo_cancelacion' => null,
            'created_at' => '2026-10-24 10:00:00',
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insert([
            'id' => 4, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'TRACTOR', 'equipo_id' => 8,
            'empleado_id' => null, 'desde' => '2026-10-25 08:00:00', 'hasta' => null, 'motivo' => null,
            'porcentaje_liquidacion' => null,
        ]);
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 2, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 1,
            'cliente_id' => 3, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'km' => 320,
            'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => 1_000_000,
            'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1,
            'flete_facturacion_ars' => 1_000_000, 'flete_liquidacion' => 800_000,
            'flete_liquidacion_ars' => 800_000, 'fecha_inicio' => '2026-10-25', 'fecha_fin' => '2026-10-30',
            'observaciones' => null,
        ]);
    }

    public function testFindReturnsAssignmentsAndStopsWithLabels(): void
    {
        $detail = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);

        self::assertNotNull($detail);
        self::assertSame('Empresa de prueba S.A.', $detail['company']['name']);
        self::assertSame(42, $detail['trip']['numero']);
        self::assertSame('Argentina', $detail['trip']['sucursal']);
        self::assertCount(3, $detail['assignments']);
        self::assertSame('Tractor / camión', $detail['assignments'][0]['rol_label']);
        self::assertSame('Juan Pérez', $detail['assignments'][2]['label']);
        self::assertSame(14.0, $detail['assignments'][2]['porcentaje_liquidacion']);
        self::assertSame(14.0, $detail['assignments'][2]['master_percentage']);
        self::assertCount(1, $detail['legs']);
        self::assertSame('Rosario', $detail['legs'][0]['origen']);
        self::assertSame(1_000_000.0, $detail['legs'][0]['flete_facturacion_ars']);
        self::assertSame('ARS', $detail['legs'][0]['moneda']);
        self::assertSame('ARS', $detail['legs'][0]['moneda_liquidacion']);
        self::assertSame(1.0, $detail['legs'][0]['cotizacion_liquidacion']);
        self::assertSame('2026-10-20', $detail['legs'][0]['fecha_inicio']);
        self::assertSame('2026-10-21', $detail['legs'][0]['fecha_fin']);
        self::assertSame('324', $detail['legs'][0]['cliente_codigo']);

        // Un cliente creado a mano tiene una clave técnica aleatoria: el tramo no la muestra.
        $this->database->table('clientes')->where('id', 3)->update(['origen' => 'MANUAL_VIAJES', 'codigo_origen' => 'ff591ef85117881650e91735d9f0f17d']);
        $manual = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);
        self::assertNull($manual['legs'][0]['cliente_codigo']);
        self::assertSame('Cliente Sur', $manual['legs'][0]['cliente']);
        self::assertSame('CHOFER', $detail['expenses'][0]['pagado_por']);
        self::assertSame(10, $detail['expenses'][0]['concepto_id']);
        self::assertSame('Peaje', $detail['expenses'][0]['concepto_catalogo']);
        self::assertSame(2.0, $detail['expenses'][0]['cantidad']);
        self::assertSame(1_000.0, $detail['expenses'][0]['importe_unitario']);
        self::assertCount(2, $detail['otherEarnings']);
        self::assertSame('Espera', $detail['otherEarnings'][0]['concepto']);
        self::assertSame(9, $detail['otherEarnings'][0]['concepto_id']);
        self::assertSame('Estadía Sider', $detail['otherEarnings'][0]['concepto_catalogo']);
        self::assertSame(1.5, $detail['otherEarnings'][0]['cantidad']);
        self::assertSame(50_000.0, $detail['otherEarnings'][0]['importe_unitario']);
        self::assertSame(75_000.0, $detail['otherEarnings'][0]['importe_ars']);
        self::assertFalse($detail['otherEarnings'][0]['generado_por_diario']);
        self::assertTrue($detail['otherEarnings'][1]['generado_por_diario']);
        self::assertSame(1, $detail['otherEarnings'][1]['diario_bordo_id']);
        self::assertCount(1, $detail['logbook']);
        self::assertSame('Frontera', $detail['logbook'][0]['tipo_label']);
        self::assertSame('Frontera Brasil', $detail['logbook'][0]['ubicacion']);
        self::assertSame(6, $detail['logbook'][0]['dias_permanencia']);
        self::assertSame(4.0, $detail['logbook'][0]['dias_calculados']);
        self::assertSame(4.0, $detail['logbook'][0]['dias_liquidados']);
        self::assertSame(2, $detail['logbook'][0]['haber_id']);
        self::assertSame(200_000.0, $detail['logbook'][0]['importe_ars']);
        self::assertCount(1, $detail['options']['expenseConcepts']);
        self::assertSame(10, $detail['options']['expenseConcepts'][0]['id']);
        self::assertTrue($detail['options']['expenseConcepts'][0]['editable']);
        self::assertCount(1, $detail['options']['earningConcepts']);
        self::assertSame(9, $detail['options']['earningConcepts'][0]['id']);
        self::assertFalse($detail['options']['earningConcepts'][0]['editable']);
        self::assertCount(2, $detail['stops']);
        self::assertSame('Cliente Sur', $detail['stops'][0]['cliente']);
        self::assertSame('Planta · Ruta 9 · Rosario', $detail['stops'][0]['domicilio']);
        self::assertSame('Tonelada tn', $detail['stops'][0]['unidad']);
    }

    public function testFindOutsideScopeReturnsNull(): void
    {
        $readModel = new CodeIgniterOperationalTripReadModel($this->database);

        self::assertNull($readModel->find(5, [20], 1));
        self::assertNull($readModel->find(6, null, 1));
    }

    public function testTheLiquidationCurrencyFallsBackToTheInvoiceCurrency(): void
    {
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2,
            'cliente_id' => 3, 'origen' => 'Córdoba', 'destino' => 'Rosario', 'km' => 320,
            'moneda' => 'USD', 'cotizacion' => 1250,
            'moneda_liquidacion' => null, 'cotizacion_liquidacion' => null,
            'flete_facturacion' => 4_700, 'flete_facturacion_ars' => 5_875_000,
            'flete_liquidacion' => 4_000, 'flete_liquidacion_ars' => 5_000_000,
            'fecha_inicio' => null, 'fecha_fin' => null, 'observaciones' => null,
        ]);

        $detail = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);

        self::assertNotNull($detail);
        self::assertCount(2, $detail['legs']);
        self::assertSame('USD', $detail['legs'][1]['moneda']);
        self::assertSame('USD', $detail['legs'][1]['moneda_liquidacion']);
        self::assertSame(1250.0, $detail['legs'][1]['cotizacion_liquidacion']);
    }

    public function testReturnsTheDriverAgreementOfEachLegAndTreatsOldLegsAsAgreedAmounts(): void
    {
        $this->database->table('viaje_operativo_tramos')->insert([
            'id' => 2, 'viaje_id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'orden' => 2,
            'cliente_id' => 3, 'origen' => 'Córdoba', 'destino' => 'Rosario', 'km' => 320,
            'moneda' => 'ARS', 'cotizacion' => 1, 'moneda_liquidacion' => 'ARS', 'cotizacion_liquidacion' => 1,
            'modo_liquidacion' => 'POR_TONELADA', 'toneladas_liquidacion' => 30, 'precio_unitario_liquidacion' => 45_000,
            'flete_facturacion' => 2_000_000, 'flete_facturacion_ars' => 2_000_000,
            'flete_liquidacion' => 1_350_000, 'flete_liquidacion_ars' => 1_350_000,
            'fecha_inicio' => null, 'fecha_fin' => null, 'observaciones' => null,
        ]);

        $detail = (new CodeIgniterOperationalTripReadModel($this->database))->find(5, [10], 1);

        self::assertNotNull($detail);
        // El tramo 1 se cargó antes de #533: sin modo, es un monto acordado.
        self::assertSame('MONTO_ACORDADO', $detail['legs'][0]['modo_liquidacion']);
        self::assertSame('Monto acordado', $detail['legs'][0]['modo_liquidacion_label']);
        self::assertNull($detail['legs'][0]['toneladas_liquidacion']);
        self::assertSame('POR_TONELADA', $detail['legs'][1]['modo_liquidacion']);
        self::assertSame('Por toneladas', $detail['legs'][1]['modo_liquidacion_label']);
        self::assertSame(30.0, $detail['legs'][1]['toneladas_liquidacion']);
        self::assertSame(45_000.0, $detail['legs'][1]['precio_unitario_liquidacion']);
        self::assertSame(1_350_000.0, $detail['legs'][1]['flete_liquidacion_ars']);
    }

    public function testSettlementPaymentIsExposedAndFilteredApartFromTheTripStatus(): void
    {
        $this->database->table('usuarios')->insert(['id' => 1, 'nombre' => 'Administración']);
        $this->database->table('viajes_operativos')->insertBatch([
            [
                'id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 43, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-11-01 08:00:00', 'fecha_regreso_planificada' => '2026-11-05 18:00:00',
                'fecha_salida_real' => '2026-11-01 08:00:00', 'fecha_regreso_real' => '2026-11-05 18:00:00',
                'km_salida' => 1_000, 'km_regreso' => 2_000, 'observaciones' => null, 'motivo_cancelacion' => null,
                'created_at' => '2026-11-01 07:00:00',
            ],
            [
                'id' => 3, 'empresa_id' => 5, 'sucursal_id' => 10, 'numero' => 44, 'estado' => 'FINALIZADO',
                'fecha_salida_planificada' => '2026-11-02 08:00:00', 'fecha_regreso_planificada' => '2026-11-06 18:00:00',
                'fecha_salida_real' => '2026-11-02 08:00:00', 'fecha_regreso_real' => '2026-11-06 18:00:00',
                'km_salida' => 3_000, 'km_regreso' => 4_000, 'observaciones' => null, 'motivo_cancelacion' => null,
                'created_at' => '2026-11-02 07:00:00',
            ],
        ]);
        $this->database->table('viaje_operativo_asignaciones')->insertBatch([
            ['id' => 10, 'viaje_id' => 2, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11, 'desde' => '2026-11-01 08:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 14.0],
            ['id' => 11, 'viaje_id' => 3, 'empresa_id' => 5, 'sucursal_id' => 10, 'rol' => 'CHOFER', 'equipo_id' => null, 'empleado_id' => 11, 'desde' => '2026-11-02 08:00:00', 'hasta' => null, 'motivo' => null, 'porcentaje_liquidacion' => 14.0],
        ]);
        $this->database->table('viaje_operativo_liquidaciones')->insert([
            'id' => 1, 'empresa_id' => 5, 'sucursal_id' => 10, 'viaje_id' => 2, 'empleado_id' => 11,
            'fecha_pago' => '2026-12-03 10:00:00', 'comision_ars' => 714_000, 'otros_haberes_ars' => 20_000,
            'gastos_chofer_ars' => 15_000, 'anticipos_ars' => 10_000, 'caja_ars' => 65_000, 'total_ars' => 674_000,
            'medio_pago_id' => null, 'comprobante' => 'R-1', 'observaciones' => null, 'pagado_por' => 1,
            'created_at' => '2026-12-03 10:00:00', 'updated_at' => null, 'anulado_at' => null,
            'anulado_por' => null, 'motivo_anulacion' => null,
        ]);

        $readModel = new CodeIgniterOperationalTripReadModel($this->database);
        $all = $readModel->list(5, [10], new OperationalTripFilters(), 1, 25);
        $byNumber = [];
        foreach ($all['items'] as $item) {
            $byNumber[$item['numero']] = $item;
        }
        self::assertTrue($byNumber[43]['liquidacion_pagada']);
        self::assertSame('2026-12-03 10:00:00', $byNumber[43]['liquidacion_pagada_at']);
        self::assertSame(674_000.0, $byNumber[43]['liquidacion_pagada_total_ars']);
        self::assertFalse($byNumber[44]['liquidacion_pagada']);

        $paid = $readModel->list(5, [10], new OperationalTripFilters(settlement: OperationalTripFilters::LIQUIDACION_PAGADA), 1, 25);
        self::assertSame([43], array_column($paid['items'], 'numero'));

        $pending = $readModel->list(5, [10], new OperationalTripFilters(settlement: OperationalTripFilters::LIQUIDACION_PENDIENTE), 1, 25);
        self::assertSame([44], array_column($pending['items'], 'numero'));

        $detail = $readModel->find(5, [10], 2);
        self::assertSame('Administración', $detail['settlement_payment']['pagado_por_nombre']);
        self::assertSame(674_000.0, $detail['settlement_payment']['total_ars']);
    }
}
