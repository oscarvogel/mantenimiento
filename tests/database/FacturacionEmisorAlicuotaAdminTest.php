<?php

declare(strict_types=1);

use App\Application\Facturacion\EmisorFiscal;
use App\Domain\Facturacion\AlicuotasIvaEstandar;
use App\Infrastructure\Facturacion\CodeIgniterAlicuotaIvaAdmin;
use App\Infrastructure\Facturacion\CodeIgniterEmisorFiscalReader;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Integracion del emisor fiscal y de la carga de alicuotas (SQLite en memoria
 * con tipos espejo de las migraciones reales): upsert por empresa, carga
 * idempotente sin pisar filas y aislamiento entre empresas.
 */
final class FacturacionEmisorAlicuotaAdminTest extends TestCase
{
    private BaseConnection $db;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La integracion requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->db->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        // Espejo de 2026-12-11-100700_AddEmisorFiscalToFacturacion.
        $this->db->query(
            'CREATE TABLE facturacion_emisores (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                empresa_id INTEGER NOT NULL UNIQUE,
                cuit VARCHAR(11) NOT NULL,
                razon_social VARCHAR(180) NOT NULL,
                nombre_fantasia VARCHAR(180) NULL,
                domicilio VARCHAR(240) NOT NULL,
                localidad VARCHAR(120) NOT NULL,
                provincia VARCHAR(120) NOT NULL,
                codigo_postal VARCHAR(20) NOT NULL,
                condicion_iva_id INT NOT NULL,
                ingresos_brutos VARCHAR(40) NULL,
                inicio_actividades DATE NULL,
                activo TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NULL,
                updated_at DATETIME NULL
            )'
        );
        // Espejo de 2026-12-11-100100_CreateFacturacionReferenciasContables.
        $this->db->query(
            'CREATE TABLE facturacion_referencias_contables (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                empresa_id INTEGER NOT NULL,
                codigo_arca INT NOT NULL,
                nombre VARCHAR(100) NOT NULL,
                porcentaje DECIMAL(6,3) NOT NULL,
                activo TINYINT NOT NULL DEFAULT 1,
                created_at DATETIME NULL,
                updated_at DATETIME NULL
            )'
        );
        $this->db->query('CREATE UNIQUE INDEX uq_facturacion_referencias_empresa_codigo ON facturacion_referencias_contables (empresa_id, codigo_arca)');

        $this->db->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa siete'],
            ['id' => 8, 'razon_social' => 'Empresa ocho'],
        ]);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEmisorSeGuardaSeLeeYElUpsertNoDuplica(): void
    {
        $store = new CodeIgniterEmisorFiscalReader($this->db);

        self::assertNull($store->find(7));

        $store->save(7, $this->emisor('20233472035', 'Empresa Siete S.A.'));
        $leido = $store->find(7);
        self::assertNotNull($leido);
        self::assertSame('20233472035', $leido->cuit);
        self::assertSame('Empresa Siete S.A.', $leido->razonSocial);
        self::assertSame('Oberá', $leido->localidad);
        self::assertSame('2009-07-01', $leido->inicioActividades);

        $store->save(7, $this->emisor('20233472035', 'Empresa Siete Renombrada S.A.'));

        self::assertSame(1, $this->db->table('facturacion_emisores')->countAllResults(), 'Una fila por empresa.');
        self::assertSame('Empresa Siete Renombrada S.A.', $store->find(7)?->razonSocial);
    }

    public function testEmisorDeOtraEmpresaNoSeVeNiSePisa(): void
    {
        $store = new CodeIgniterEmisorFiscalReader($this->db);
        $store->save(8, $this->emisor('20111111112', 'Empresa Ocho S.A.'));

        self::assertNull($store->find(7));

        $store->save(7, $this->emisor('20233472035', 'Empresa Siete S.A.'));

        self::assertSame('Empresa Ocho S.A.', $store->find(8)?->razonSocial);
        self::assertSame('Empresa Siete S.A.', $store->find(7)?->razonSocial);
    }

    public function testCargarEstandaresEsIdempotenteYNoPisa(): void
    {
        $admin = new CodeIgniterAlicuotaIvaAdmin($this->db);

        self::assertSame(6, $admin->cargarEstandares(7, AlicuotasIvaEstandar::ALICUOTAS));
        self::assertSame(0, $admin->cargarEstandares(7, AlicuotasIvaEstandar::ALICUOTAS), 'La segunda vez no inserta nada.');
        self::assertSame(6, $this->db->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());

        $row = $this->db->table('facturacion_referencias_contables')
            ->where('empresa_id', 7)->where('codigo_arca', 5)->get()->getRowArray();
        self::assertSame('IVA 21%', $row['nombre']);
        self::assertSame(21.0, (float) $row['porcentaje']);

        // Una alicuota personalizada no se pisa ni se duplica.
        $this->db->table('facturacion_referencias_contables')->where('empresa_id', 7)->where('codigo_arca', 5)
            ->update(['nombre' => 'IVA 21% (mi tarifa)', 'porcentaje' => '20.000']);
        self::assertSame(0, $admin->cargarEstandares(7, AlicuotasIvaEstandar::ALICUOTAS));

        $row = $this->db->table('facturacion_referencias_contables')
            ->where('empresa_id', 7)->where('codigo_arca', 5)->get()->getRowArray();
        self::assertSame('IVA 21% (mi tarifa)', $row['nombre']);
        self::assertSame(20.0, (float) $row['porcentaje']);
    }

    public function testCargarEstandaresNoTocaOtraEmpresa(): void
    {
        $admin = new CodeIgniterAlicuotaIvaAdmin($this->db);
        $admin->cargarEstandares(7, AlicuotasIvaEstandar::ALICUOTAS);

        self::assertSame(0, $this->db->table('facturacion_referencias_contables')->where('empresa_id', 8)->countAllResults());

        self::assertSame(6, $admin->cargarEstandares(8, AlicuotasIvaEstandar::ALICUOTAS));
        self::assertSame(6, $this->db->table('facturacion_referencias_contables')->where('empresa_id', 7)->countAllResults());
    }

    private function emisor(string $cuit, string $razonSocial): EmisorFiscal
    {
        return new EmisorFiscal(
            cuit: $cuit,
            razonSocial: $razonSocial,
            nombreFantasia: null,
            domicilio: 'Concepción del Uruguay 2064',
            localidad: 'Oberá',
            provincia: 'Misiones',
            codigoPostal: '3360',
            condicionIvaId: 1,
            ingresosBrutos: '9146718849',
            inicioActividades: '2009-07-01',
        );
    }
}
