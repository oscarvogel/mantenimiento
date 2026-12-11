<?php

declare(strict_types=1);

use App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionStore;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Doble reversible del encrypter: en test no hay encryption.key configurada y
 * el servicio real lanzaria. Mismo patron que ClaimReadingReminderTest.
 */
final class FacturacionReversibleEncrypterFake
{
    public function encrypt(string $value): string
    {
        return 'cipher:' . base64_encode($value);
    }

    public function decrypt(string $value): string
    {
        if (! str_starts_with($value, 'cipher:')) {
            return '';
        }

        $decoded = base64_decode(substr($value, 7), true);

        return $decoded === false ? '' : $decoded;
    }
}

/**
 * Integracion del store de conexiones con base real (SQLite en memoria con
 * el schema de la migracion): cifrado, activo=0 y aislamiento entre empresas.
 */
final class FacturacionConnectionStoreTest extends TestCase
{
    private BaseConnection $db;

    private FacturacionReversibleEncrypterFake $encrypter;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La integracion del store requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        // Schema espejo de 2026-12-10-100000_CreateFacturacionConexiones.
        $this->db->query('CREATE TABLE empresas (id INTEGER PRIMARY KEY, razon_social TEXT)');
        $this->db->query(
            'CREATE TABLE facturacion_conexiones (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                empresa_id INTEGER NOT NULL UNIQUE,
                base_url TEXT NOT NULL,
                ambiente TEXT NOT NULL,
                api_key_cifrada TEXT NOT NULL,
                timeout_segundos INTEGER NOT NULL DEFAULT 60,
                cuit_emisor TEXT NULL,
                activo INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NULL,
                updated_at TEXT NULL
            )'
        );

        $this->encrypter = new FacturacionReversibleEncrypterFake();
        Services::injectMock('encrypter', $this->encrypter);

        $this->db->table('empresas')->insertBatch([
            ['id' => 7, 'razon_social' => 'Empresa siete'],
            ['id' => 8, 'razon_social' => 'Empresa ocho'],
        ]);
    }

    protected function tearDown(): void
    {
        Services::injectMock('encrypter', null);
        $this->db->close();
    }

    public function testDevuelveLaConexionConLaClaveDescifrada(): void
    {
        $this->guardar(7, 'clave-secreta-siete');

        $connection = (new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(7);

        self::assertNotNull($connection);
        self::assertSame('https://portal.example.test', $connection->baseUrl);
        self::assertSame('homologacion', $connection->ambiente);
        self::assertSame('clave-secreta-siete', $connection->apiKey);
        self::assertSame(45, $connection->timeoutSegundos);
        self::assertNull($connection->cuitEmisor);

        $stored = $this->db->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray();
        self::assertStringNotContainsString(
            'clave-secreta-siete',
            (string) $stored['api_key_cifrada'],
            'La clave nunca se guarda en texto plano.',
        );
    }

    public function testDevuelveElCuitDelCertificado(): void
    {
        $this->guardar(7, 'clave-secreta-siete', cuitEmisor: '20233472035');

        $connection = (new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(7);

        self::assertSame('20233472035', $connection?->cuitEmisor);
    }

    public function testUnCuitDeCertificadoInvalidoInvalidaLaConexion(): void
    {
        $this->guardar(7, 'clave-secreta-siete', cuitEmisor: '2023347203');

        self::assertNull((new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(7));
    }

    public function testConexionInactivaSeTrataComoInexistente(): void
    {
        $this->guardar(7, 'clave-secreta-siete', activo: 0);

        self::assertNull((new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(7));
    }

    public function testEmpresaSinConexionDevuelveNull(): void
    {
        self::assertNull((new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(8));
    }

    public function testCadaEmpresaResuelveSuPropiaConexion(): void
    {
        $this->guardar(7, 'clave-secreta-siete');
        $this->guardar(8, 'clave-secreta-ocho', ambiente: 'produccion');

        $store = new CodeIgniterFacturacionConnectionStore($this->db);

        self::assertSame('clave-secreta-siete', $store->forCompany(7)?->apiKey);
        self::assertSame('homologacion', $store->forCompany(7)?->ambiente);
        self::assertSame('clave-secreta-ocho', $store->forCompany(8)?->apiKey);
        self::assertSame('produccion', $store->forCompany(8)?->ambiente);
    }

    private function guardar(int $empresaId, string $apiKey, string $ambiente = 'homologacion', int $activo = 1, ?string $cuitEmisor = null): void
    {
        $this->db->table('facturacion_conexiones')->insert([
            'empresa_id' => $empresaId,
            'base_url' => 'https://portal.example.test',
            'ambiente' => $ambiente,
            'api_key_cifrada' => base64_encode($this->encrypter->encrypt($apiKey)),
            'timeout_segundos' => 45,
            'activo' => $activo,
            'cuit_emisor' => $cuitEmisor,
        ]);
    }
}
