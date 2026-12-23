<?php

declare(strict_types=1);

use App\Application\Audit\AuditAction;
use App\Application\Audit\AuditEntry;
use App\Application\Audit\Port\AuditTrail;
use App\Application\CustomerAccounts\AnnulCustomerCharge;
use App\Application\CustomerAccounts\ExceptTripFromForecast;
use App\Application\CustomerAccounts\FormalizeLegCharge;
use App\Application\CustomerAccounts\FormalizeLegChargeCommand;
use App\Application\CustomerAccounts\LegForecastReconciler;
use App\Application\CustomerAccounts\ListCustomerAccounts;
use App\Application\CustomerAccounts\MarkLegNonCollectible;
use App\Application\CustomerAccounts\Port\CustomerAccountsClock;
use App\Application\CustomerAccounts\ReopenNonCollectibleLeg;
use App\Application\Identity\ActorContext;
use App\Database\Migrations\AddMultimonedaCustomerAccounts;
use App\Database\Migrations\CreateCustomerAccounts;
use App\Database\Migrations\CreateCustomerLegForecasts;
use App\Domain\CustomerAccounts\ForecastChange;
use App\Domain\CustomerAccounts\LegForecast;
use App\Infrastructure\CustomerAccounts\CodeIgniterBillableLegLookup;
use App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountReadModel;
use App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountRepository;
use App\Infrastructure\CustomerAccounts\CodeIgniterCustomerAccountsUnitOfWork;
use App\Infrastructure\CustomerAccounts\CodeIgniterExchangeRateCatalog;
use App\Infrastructure\CustomerAccounts\CodeIgniterLegForecastRepository;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Deuda prevista por tramo (#589) de punta a punta: migración real, adaptadores
 * CI4 y casos de uso, sobre SQLite (o MySQL con CUSTOMER_ACCOUNTS_MYSQL). Los
 * tipos de las columnas de Viajes y Clientes replican los de sus migraciones
 * (AGENTS.md, DoD 9). Los cambios del viaje se simulan escribiendo el tramo,
 * como lo hace el repositorio de Viajes, y avisando al reconciliador.
 */
final class CustomerLegForecastIntegrationTest extends TestCase
{
    private const ALL = ['clientes.cc.ver', 'clientes.cc.formalizar'];

    private BaseConnection $db;

    /** @var list<AuditEntry> */
    private array $audited = [];

    protected function setUp(): void
    {
        // Por defecto corre en SQLite. Con CUSTOMER_ACCOUNTS_MYSQL=host:usuario:clave:base
        // corre contra MySQL/MariaDB real, con InnoDB y foreign keys activas.
        $mysql = getenv('CUSTOMER_ACCOUNTS_MYSQL');
        if (is_string($mysql) && $mysql !== '') {
            [$host, $user, $password, $database] = explode(':', $mysql);
            $this->db = Database::connect(['hostname' => $host, 'username' => $user, 'password' => $password, 'database' => $database, 'DBDriver' => 'MySQLi', 'DBPrefix' => '', 'DBDebug' => true, 'charset' => 'utf8mb4', 'DBCollat' => 'utf8mb4_general_ci'], false);
            $this->db->query('SET FOREIGN_KEY_CHECKS = 0');
            // Las tablas de cobranza (#588) se limpian también: sus claves foráneas
            // apuntan a los cargos y bloquean el borrado si quedan filas de otra prueba.
            foreach (['cliente_cc_previstos_excepciones', 'cliente_cc_previstos', 'cliente_cc_imputaciones', 'cliente_cc_pagos', 'cliente_cc_movimientos', 'cliente_cc_tramos_no_cobrables', 'cliente_cc_cargos', 'rol_permisos', 'roles', 'permisos', 'viajes_cotizaciones', 'viajes_monedas', 'viaje_operativo_tramos', 'viajes_operativos', 'clientes', 'sucursales', 'usuarios', 'empresas'] as $table) {
                $this->db->query('DROP TABLE IF EXISTS ' . $table);
            }
            $this->db->query('SET FOREIGN_KEY_CHECKS = 1');
            $pk = 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $int = 'INT UNSIGNED';
            $engine = ' ENGINE=InnoDB';
        } else {
            if (! extension_loaded('sqlite3')) {
                $this->markTestSkipped('La prueba de integración requiere sqlite3.');
            }
            $this->db = Database::connect(['database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true], false);
            $pk = 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $int = 'INTEGER';
            $engine = '';
        }
        foreach ([
            "CREATE TABLE empresas (id {$pk})",
            "CREATE TABLE usuarios (id {$pk}, nombre VARCHAR(255))",
            "CREATE TABLE sucursales (id {$pk}, empresa_id {$int}, nombre VARCHAR(255))",
            "CREATE TABLE clientes (id {$pk}, empresa_id {$int} NOT NULL, nombre VARCHAR(255), identificacion_fiscal VARCHAR(50) NULL, email VARCHAR(255) NULL, telefono VARCHAR(50) NULL, activo TINYINT DEFAULT 1, deleted_at DATETIME NULL, UNIQUE KEY uq_clientes_empresa_id (empresa_id, id))",
            "CREATE TABLE viajes_operativos (id {$pk}, empresa_id {$int}, sucursal_id {$int}, numero {$int}, estado VARCHAR(20) DEFAULT 'PLANIFICADO', fecha_regreso_real DATETIME NULL, UNIQUE KEY uq_viajes_operativos_empresa_id (empresa_id, id))",
            "CREATE TABLE viaje_operativo_tramos (id {$pk}, viaje_id {$int}, empresa_id {$int} NOT NULL, sucursal_id {$int}, orden {$int}, cliente_id {$int} NULL, origen VARCHAR(200), destino VARCHAR(200), moneda CHAR(3) DEFAULT 'ARS', cotizacion DECIMAL(18,6) DEFAULT 1, flete_facturacion DECIMAL(18,4) NULL, flete_facturacion_ars DECIMAL(18,4) NULL, fecha_inicio DATE NULL, fecha_fin DATE NULL, anulado_at DATETIME NULL, anulado_por {$int} NULL, motivo_anulacion VARCHAR(500) NULL, UNIQUE KEY uq_viaje_operativo_tramos_empresa_id (empresa_id, id))",
            "CREATE TABLE viajes_monedas (id {$pk}, codigo CHAR(3), activo TINYINT)",
            "CREATE TABLE viajes_cotizaciones (id {$pk}, empresa_id {$int}, moneda CHAR(3), cotizacion DECIMAL(18,6), updated_at DATETIME NULL)",
            "CREATE TABLE permisos (id {$pk}, clave VARCHAR(100) UNIQUE, descripcion VARCHAR(255), created_at DATETIME NULL, updated_at DATETIME NULL)",
            "CREATE TABLE roles (id {$pk}, nombre VARCHAR(100))",
            "CREATE TABLE rol_permisos (id {$pk}, rol_id {$int}, permiso_id {$int}, created_at DATETIME NULL)",
        ] as $sql) {
            $this->db->query(($engine === '' ? preg_replace('/, UNIQUE KEY [a-z_]+ \(/', ', UNIQUE (', $sql) : $sql) . $engine);
        }
        $this->db->table('empresas')->insertBatch([['id' => 5], ['id' => 6]]);
        $this->db->table('usuarios')->insert(['id' => 1, 'nombre' => 'Carlos']);
        $this->db->table('sucursales')->insertBatch([['id' => 2, 'empresa_id' => 5, 'nombre' => 'Argentina'], ['id' => 3, 'empresa_id' => 5, 'nombre' => 'Brasil']]);
        $this->db->table('clientes')->insertBatch([
            ['id' => 4, 'empresa_id' => 5, 'nombre' => 'Grupo Pluma'],
            ['id' => 7, 'empresa_id' => 5, 'nombre' => 'Lottus Transportes'],
            ['id' => 8, 'empresa_id' => 6, 'nombre' => 'Cliente de otra empresa'],
        ]);
        $this->db->table('viajes_operativos')->insertBatch([
            ['id' => 16, 'empresa_id' => 5, 'sucursal_id' => 2, 'numero' => 16, 'estado' => 'FINALIZADO', 'fecha_regreso_real' => '2026-11-02 00:00:00'],
            ['id' => 17, 'empresa_id' => 5, 'sucursal_id' => 2, 'numero' => 17, 'estado' => 'EN_CURSO', 'fecha_regreso_real' => null],
            ['id' => 18, 'empresa_id' => 5, 'sucursal_id' => 3, 'numero' => 18, 'estado' => 'FINALIZADO', 'fecha_regreso_real' => '2026-11-05 00:00:00'],
        ]);
        $this->db->table('viaje_operativo_tramos')->insertBatch([
            ['id' => 9, 'viaje_id' => 16, 'empresa_id' => 5, 'sucursal_id' => 2, 'orden' => 1, 'cliente_id' => 4, 'origen' => 'Umuarama', 'destino' => 'Santiago', 'moneda' => 'USD', 'cotizacion' => 1530, 'flete_facturacion' => 2800, 'flete_facturacion_ars' => 4_284_000],
            ['id' => 10, 'viaje_id' => 16, 'empresa_id' => 5, 'sucursal_id' => 2, 'orden' => 2, 'cliente_id' => 7, 'origen' => 'San Juan', 'destino' => 'Curitiba', 'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => 4_147_000, 'flete_facturacion_ars' => 4_147_000],
            ['id' => 11, 'viaje_id' => 16, 'empresa_id' => 5, 'sucursal_id' => 2, 'orden' => 3, 'cliente_id' => null, 'origen' => 'Curitiba', 'destino' => 'Posadas', 'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => null, 'flete_facturacion_ars' => null],
            ['id' => 12, 'viaje_id' => 17, 'empresa_id' => 5, 'sucursal_id' => 2, 'orden' => 1, 'cliente_id' => 4, 'origen' => 'Rosario', 'destino' => 'Córdoba', 'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => 1000, 'flete_facturacion_ars' => 1000],
            ['id' => 13, 'viaje_id' => 18, 'empresa_id' => 5, 'sucursal_id' => 3, 'orden' => 1, 'cliente_id' => 7, 'origen' => 'Foz', 'destino' => 'Posadas', 'moneda' => 'BRL', 'cotizacion' => 280, 'flete_facturacion' => 3000, 'flete_facturacion_ars' => 840_000],
        ]);
        $this->db->table('viajes_monedas')->insertBatch([['codigo' => 'USD', 'activo' => 1], ['codigo' => 'BRL', 'activo' => 1]]);
        $this->db->table('roles')->insertBatch([['id' => 1, 'nombre' => 'Administrador'], ['id' => 2, 'nombre' => 'Gerencial'], ['id' => 3, 'nombre' => 'Consulta']]);
        $this->db->table('permisos')->insert(['clave' => 'viajes.economico.ver', 'descripcion' => 'x']);
        $this->db->table('rol_permisos')->insert(['rol_id' => 2, 'permiso_id' => 1]);

        require_once APPPATH . 'Database/Migrations/2026-11-18-090000_CreateCustomerAccounts.php';
        (new CreateCustomerAccounts(Database::forge($this->db)))->up();
        require_once APPPATH . 'Database/Migrations/2026-11-26-100000_AddMultimonedaCustomerAccounts.php';
        (new AddMultimonedaCustomerAccounts(Database::forge($this->db)))->up();
        require_once APPPATH . 'Database/Migrations/2026-12-02-100000_CreateCustomerLegForecasts.php';
        (new CreateCustomerLegForecasts(Database::forge($this->db)))->up();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testLegWithCustomerAndFreightForecastsDebtWithoutTouchingTheLedger(): void
    {
        self::assertSame(ForecastChange::CREATE, $this->reconcile(12));

        $row = $this->active(12);
        self::assertSame(4, (int) $row['cliente_id']);
        self::assertSame('ARS', $row['moneda']);
        self::assertEqualsWithDelta(1000.0, (float) $row['importe_original'], 0.0001);
        self::assertEqualsWithDelta(1000.0, (float) $row['importe_ars'], 0.0001);
        self::assertSame(0, $this->db->table('cliente_cc_movimientos')->countAllResults(), 'El previsto no es deuda exigible: no entra al libro.');
        self::assertSame(0, $this->db->table('cliente_cc_cargos')->countAllResults());
        self::assertSame(AuditAction::CLIENTE_CC_PREVISTO_RECONOCIDO, $this->audited[0]->action);
    }

    public function testRepeatingTheNoticeDoesNotDuplicateTheForecast(): void
    {
        $this->reconcile(12);

        self::assertSame(ForecastChange::KEEP, $this->reconcile(12));
        self::assertSame(ForecastChange::KEEP, $this->reconcile(12));
        self::assertSame(1, $this->db->table('cliente_cc_previstos')->countAllResults());
        self::assertCount(1, $this->audited);
    }

    public function testChangingTheFreightReplacesTheForecastAndKeepsTheHistory(): void
    {
        $this->reconcile(12);
        $first = (int) $this->active(12)['id'];
        $this->leg(12, ['flete_facturacion' => 1500, 'flete_facturacion_ars' => 1500]);

        self::assertSame(ForecastChange::REPLACE, $this->reconcile(12));

        $previous = $this->db->table('cliente_cc_previstos')->where('id', $first)->get()->getRowArray();
        self::assertSame('REEMPLAZADO', $previous['estado']);
        self::assertNull($previous['clave_vigente']);
        $current = $this->active(12);
        self::assertSame($first, (int) $current['reemplaza_id']);
        self::assertEqualsWithDelta(1500.0, (float) $current['importe_original'], 0.0001);
        $audit = end($this->audited);
        self::assertSame(AuditAction::CLIENTE_CC_PREVISTO_MODIFICADO, $audit->action);
        self::assertSame('1000.00', $audit->before['importe_original']);
        self::assertSame('1500.00', $audit->after['importe_original']);
    }

    public function testChangingTheCustomerMovesTheForecastToTheNewCustomer(): void
    {
        $this->reconcile(12);
        $this->leg(12, ['cliente_id' => 7]);

        self::assertSame(ForecastChange::REPLACE, $this->reconcile(12));
        self::assertSame(7, (int) $this->active(12)['cliente_id']);
        self::assertSame(0, $this->db->table('cliente_cc_previstos')->where('cliente_id', 4)->where('estado', 'VIGENTE')->countAllResults());
    }

    public function testRemovingCustomerOrFreightCancelsAndAddingThemBackForecastsAgain(): void
    {
        $this->reconcile(12);
        $this->leg(12, ['flete_facturacion' => null, 'flete_facturacion_ars' => null]);

        self::assertSame(ForecastChange::CANCEL, $this->reconcile(12));
        self::assertNull($this->active(12));
        self::assertSame('SIN_VALORIZAR', $this->db->table('cliente_cc_previstos')->get()->getRowArray()['motivo_cierre']);

        $this->leg(12, ['flete_facturacion' => 1000, 'flete_facturacion_ars' => 1000]);
        self::assertSame(ForecastChange::CREATE, $this->reconcile(12));
        self::assertSame(2, $this->db->table('cliente_cc_previstos')->countAllResults());
    }

    public function testCancelledLegAndCancelledTripStopForecasting(): void
    {
        $this->reconcile(12);
        $this->leg(12, ['anulado_at' => '2026-11-17 10:00:00']);
        self::assertSame(ForecastChange::CANCEL, $this->reconcile(12));
        self::assertSame('TRAMO_ANULADO', $this->db->table('cliente_cc_previstos')->get()->getRowArray()['motivo_cierre']);

        $this->reconcile(9);
        $this->reconcile(10);
        $this->db->table('viajes_operativos')->where('id', 16)->update(['estado' => 'CANCELADO']);
        $this->reconciler()->reconcileTrip($this->actor(), 5, 16);
        self::assertNull($this->active(9));
        self::assertNull($this->active(10));
        self::assertSame(2, $this->db->table('cliente_cc_previstos')->where('motivo_cierre', 'VIAJE_CANCELADO')->countAllResults());
    }

    public function testForeignCurrencyWithoutRateKeepsTheDebtWithoutInventingPesos(): void
    {
        $this->leg(13, ['cotizacion' => null, 'flete_facturacion_ars' => null]);

        $this->reconcile(13);

        $row = $this->active(13);
        self::assertSame('BRL', $row['moneda']);
        self::assertEqualsWithDelta(3000.0, (float) $row['importe_original'], 0.0001);
        self::assertNull($row['importe_ars']);
    }

    public function testFormalizingTurnsTheForecastIntoTheChargeWithoutDuplicates(): void
    {
        $this->reconcile(9);
        $forecastId = (int) $this->active(9)['id'];

        $chargeId = $this->formalize(9, 2800.0, 'USD', 1578.0);

        $forecast = $this->db->table('cliente_cc_previstos')->where('id', $forecastId)->get()->getRowArray();
        self::assertSame('FORMALIZADO', $forecast['estado']);
        self::assertSame($chargeId, (int) $forecast['cargo_id']);
        self::assertNull($forecast['clave_vigente']);
        self::assertSame(1, $this->db->table('cliente_cc_cargos')->where('tramo_id', 9)->countAllResults());
        self::assertSame(1, $this->db->table('cliente_cc_movimientos')->countAllResults(), 'Un único asiento: el de la formalización.');

        $audit = end($this->audited);
        self::assertSame(AuditAction::CLIENTE_CC_PREVISTO_FORMALIZADO, $audit->action);
        self::assertSame('0.00', $audit->after['diferencia_original']);
        self::assertSame('134400.00', $audit->after['diferencia_ars'], 'USD 2.800 a 1.578 contra lo previsto a 1.530.');

        self::assertSame(ForecastChange::NONE, $this->reconcile(9), 'Un tramo formalizado ya no prevé deuda.');
    }

    public function testLegFormalizedWithoutAForecastStillWorks(): void
    {
        // Tramos cargados antes de #589: no hay previsto y no se genera uno retroactivo.
        $this->formalize(10, 4_147_000.0, 'ARS', null);

        self::assertSame(0, $this->db->table('cliente_cc_previstos')->countAllResults());
        self::assertSame(1, $this->db->table('cliente_cc_cargos')->countAllResults());
    }

    public function testAnnullingTheChargeBringsTheForecastBack(): void
    {
        $this->reconcile(9);
        $chargeId = $this->formalize(9, 2800.0, 'USD', 1578.0);

        (new AnnulCustomerCharge($this->repository(), $this->uow(), $this->clock(), $this->audit(), $this->reconciler()))
            ->execute($this->actor(), $chargeId, 'Memo con importe equivocado');

        $row = $this->active(9);
        self::assertNotNull($row);
        self::assertEqualsWithDelta(2800.0, (float) $row['importe_original'], 0.0001);
        self::assertSame(2, $this->db->table('cliente_cc_previstos')->countAllResults());
    }

    public function testNonCollectibleCancelsTheForecastAndReopeningRestoresIt(): void
    {
        $this->reconcile(9);

        (new MarkLegNonCollectible(new CodeIgniterBillableLegLookup($this->db), $this->repository(), $this->uow(), $this->clock(), $this->audit(), $this->reconciler()))
            ->execute($this->actor(), 9, 'Viaje de cortesía al cliente');
        self::assertNull($this->active(9));
        self::assertSame('NO_COBRABLE', $this->db->table('cliente_cc_previstos')->get()->getRowArray()['motivo_cierre']);

        (new ReopenNonCollectibleLeg(new CodeIgniterBillableLegLookup($this->db), $this->repository(), $this->uow(), $this->clock(), $this->audit(), $this->reconciler()))
            ->execute($this->actor(), 9, 'Se acordó cobrarlo');
        self::assertNotNull($this->active(9));
    }

    public function testTripExceptionNeedsReasonAndPermissionAndCanBeLifted(): void
    {
        $this->reconcile(12);

        try {
            $this->exceptions()->except(new ActorContext(1, 5, false, true, [], ['clientes.cc.ver'], []), 17, 'Viaje de prueba');
            self::fail('Sin permiso de formalizar no se exceptúa.');
        } catch (DomainException) {
        }
        try {
            $this->exceptions()->except($this->actor(), 17, 'no');
            self::fail('La excepción necesita motivo.');
        } catch (DomainException) {
        }

        $this->exceptions()->except($this->actor(), 17, 'Lo factura el cliente final');
        self::assertNull($this->active(12));
        self::assertSame(ForecastChange::NONE, $this->reconcile(12), 'Editar el viaje exceptuado no vuelve a prever deuda.');

        $this->exceptions()->lift($this->actor(), 17, 'Se vuelve al circuito normal');
        self::assertNotNull($this->active(12));
        $this->expectException(DomainException::class);
        $this->exceptions()->lift($this->actor(), 17, 'Otra vez');
    }

    public function testTripExceptionRespectsCompanyAndBranch(): void
    {
        $this->expectException(DomainException::class);
        // Sucursal 2 únicamente: el viaje 18 es de la sucursal 3.
        $this->exceptions()->except(new ActorContext(1, 5, false, false, [], self::ALL, [2]), 18, 'Fuera de mi sucursal');
    }

    public function testNoticeForAnotherCompanyLegCreatesNothing(): void
    {
        self::assertSame(ForecastChange::NONE, $this->reconciler()->reconcileLeg($this->actor(), 6, 12));
        self::assertSame(0, $this->db->table('cliente_cc_previstos')->countAllResults());
    }

    public function testActiveKeyBlocksASecondActiveForecastForTheSameLeg(): void
    {
        $this->reconcile(12);
        $forecast = LegForecast::restore(12, 17, 2, 4, 'ARS', 100_000, 1_000_000, 100_000);

        $this->expectException(Throwable::class);
        (new CodeIgniterLegForecastRepository($this->db))->add(5, $forecast, null, 1, new DateTimeImmutable('2026-11-17'));
    }

    public function testAccountListShowsTheForecastApartFromTheBalance(): void
    {
        // Cliente 4: previsto USD 2.800 (tramo 9) y ARS 1.000 (tramo 12), sin deuda exigible.
        $this->reconcile(9);
        $this->reconcile(12);
        // Cliente 7: un tramo con cliente y sin flete todavía.
        $this->leg(10, ['flete_facturacion' => null, 'flete_facturacion_ars' => null]);
        $this->db->table('viajes_operativos')->where('id', 16)->update(['estado' => 'EN_CURSO']);
        $this->reconcile(10);

        $result = (new CodeIgniterCustomerAccountReadModel($this->db))->customerBalances(5, null, null, 1, 25);
        $rows = array_column($result['rows'], null, 'id');

        self::assertArrayHasKey(4, $rows, 'Un cliente con solo deuda prevista aparece en el listado.');
        self::assertSame(0.0, $rows[4]['saldo_ars'], 'El previsto no suma al saldo exigible.');
        self::assertSame([], $rows[4]['balances']);
        self::assertSame(2, $rows[4]['previsto']['tramos']);
        self::assertSame(2800.0, $rows[4]['previsto']['currencies']['USD']['importe']);
        self::assertSame(1000.0, $rows[4]['previsto']['currencies']['ARS']['importe']);
        self::assertSame(4_285_000.0, $rows[4]['previsto']['ars'], 'USD 2.800 a 1.530 más ARS 1.000.');
        self::assertArrayNotHasKey(7, $rows, 'Sin previsto ni movimientos, el cliente no aparece.');
        self::assertSame(2, $result['totals']['previsto']['tramos']);
        self::assertSame(4_285_000.0, $result['totals']['previsto']['ars']);

        $usd = (new CodeIgniterCustomerAccountReadModel($this->db))->customerBalances(5, null, 'USD', 1, 25);
        self::assertSame([4], array_column($usd['rows'], 'id'), 'El filtro por moneda también mira el previsto.');
    }

    public function testCustomerBalanceIncludesWhatIsLoadedInTheTripsAndFollowsItsChanges(): void
    {
        $this->reconcile(12);
        $list = fn (): array => (new ListCustomerAccounts(new CodeIgniterCustomerAccountReadModel($this->db), new CodeIgniterExchangeRateCatalog($this->db)))
            ->execute($this->actor())['rows'][0];

        self::assertSame(1000.0, $list()['total']['ars'], 'El saldo del cliente ya refleja el flete cargado.');
        self::assertSame(0.0, $list()['total']['formalizado_ars']);

        $this->leg(12, ['flete_facturacion' => 1500, 'flete_facturacion_ars' => 1500]);
        $this->reconcile(12);
        self::assertSame(1500.0, $list()['total']['ars'], 'Cambiar el flete cambia el saldo, sin asientos.');
        self::assertSame(0, $this->db->table('cliente_cc_movimientos')->countAllResults());
    }

    public function testForecastWithoutRateIsNotConsolidatedAsComplete(): void
    {
        $this->leg(13, ['cotizacion' => null, 'flete_facturacion_ars' => null]);
        $this->reconcile(13);

        $row = (new CodeIgniterCustomerAccountReadModel($this->db))->customerBalances(5, null, null, 1, 25)['rows'][0];

        self::assertNull($row['previsto']['ars']);
        self::assertSame(['BRL'], $row['previsto']['monedas_sin_cotizacion']);
    }

    public function testStatementListsForecastLegsAndUnvaluedLegs(): void
    {
        $this->reconcile(12);
        $this->db->table('viaje_operativo_tramos')->insert(['id' => 14, 'viaje_id' => 17, 'empresa_id' => 5, 'sucursal_id' => 2, 'orden' => 2, 'cliente_id' => 4, 'origen' => 'Córdoba', 'destino' => 'Mendoza', 'moneda' => 'ARS', 'cotizacion' => 1, 'flete_facturacion' => null]);

        $statement = (new CodeIgniterCustomerAccountReadModel($this->db))->customerStatement(5, 4);

        self::assertNotNull($statement);
        self::assertSame(0.0, $statement['totals']['saldo_ars']);
        self::assertCount(1, $statement['forecast']['legs']);
        self::assertSame(17, $statement['forecast']['legs'][0]['viaje_numero']);
        self::assertSame('Rosario', $statement['forecast']['legs'][0]['origen']);
        self::assertSame(1000.0, $statement['forecast']['legs'][0]['importe']);
        self::assertSame([14], array_column($statement['forecast']['unvalued'], 'tramo_id'));
        self::assertSame(1000.0, $statement['forecast']['summary']['ars']);
    }

    public function testDownRefusesOnceThereAreForecasts(): void
    {
        $this->reconcile(12);

        $this->expectException(RuntimeException::class);
        (new CreateCustomerLegForecasts(Database::forge($this->db)))->down();
    }

    public function audited(AuditEntry $entry): void
    {
        $this->audited[] = $entry;
    }

    private function reconcile(int $legId): ForecastChange
    {
        return $this->reconciler()->reconcileLeg($this->actor(), 5, $legId);
    }

    /** @param array<string,mixed> $values */
    private function leg(int $legId, array $values): void
    {
        $this->db->table('viaje_operativo_tramos')->where('id', $legId)->update($values);
    }

    /** @return array<string,mixed>|null */
    private function active(int $legId): ?array
    {
        return $this->db->table('cliente_cc_previstos')->where('empresa_id', 5)->where('clave_vigente', 'TRAMO:' . $legId)->get()->getRowArray();
    }

    private function formalize(int $legId, float $amount, string $currency, ?float $rate): int
    {
        return (new FormalizeLegCharge(
            new CodeIgniterBillableLegLookup($this->db),
            $this->repository(),
            new CodeIgniterExchangeRateCatalog($this->db),
            $this->uow(),
            $this->clock(),
            $this->audit(),
            $this->reconciler(),
        ))->execute($this->actor(), new FormalizeLegChargeCommand(
            $legId, 'MEMO_AUTORIZADO', new DateTimeImmutable('2026-11-10'), 'M-77', null, $amount, $currency, $rate,
        ));
    }

    private function reconciler(): LegForecastReconciler
    {
        return new LegForecastReconciler(
            new CodeIgniterBillableLegLookup($this->db),
            $this->repository(),
            new CodeIgniterLegForecastRepository($this->db),
            $this->uow(),
            $this->clock(),
            $this->audit(),
        );
    }

    private function exceptions(): ExceptTripFromForecast
    {
        return new ExceptTripFromForecast(new CodeIgniterLegForecastRepository($this->db), $this->reconciler(), $this->uow(), $this->clock(), $this->audit());
    }

    private function audit(): AuditTrail
    {
        $test = $this;

        return new class ($test) implements AuditTrail {
            public function __construct(private readonly CustomerLegForecastIntegrationTest $test)
            {
            }

            public function record(AuditEntry $entry): void
            {
                $this->test->audited($entry);
            }
        };
    }

    private function repository(): CodeIgniterCustomerAccountRepository
    {
        return new CodeIgniterCustomerAccountRepository($this->db);
    }

    private function uow(): CodeIgniterCustomerAccountsUnitOfWork
    {
        return new CodeIgniterCustomerAccountsUnitOfWork($this->db);
    }

    private function clock(): CustomerAccountsClock
    {
        return new class () implements CustomerAccountsClock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-11-17 18:00:00');
            }
        };
    }

    private function actor(): ActorContext
    {
        return new ActorContext(1, 5, false, true, [], self::ALL, []);
    }
}
