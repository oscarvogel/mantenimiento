<?php

declare(strict_types=1);

use App\Application\Facturacion\ConexionFacturacionInput;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionStore;
use App\Infrastructure\Facturacion\CodeIgniterFacturacionConnectionSettings;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * Doble reversible del encrypter (el patron de FacturacionConnectionStoreTest):
 * en test no hay encryption.key configurada y el servicio real lanzaria.
 */
final class FacturacionConfiguracionEncrypterFake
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

final class FacturacionConfiguracionEncrypterRotoFake
{
    public function encrypt(string $value): string
    {
        throw new RuntimeException('encryption.key faltante (fake para el test)');
    }

    public function decrypt(string $value): string
    {
        return '';
    }
}

/**
 * Integracion de la configuracion de la conexion (SQLite en memoria con el
 * schema de la migracion real): vista enmascarada sin descifrar, cifrado al
 * guardar, conservacion de la clave y aislamiento por empresa.
 */
final class FacturacionConnectionSettingsTest extends TestCase
{
    private BaseConnection $db;

    private FacturacionConfiguracionEncrypterFake $encrypter;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('La integracion de configuracion requiere sqlite3.');
        }

        $this->db = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        // Schema espejo de 2026-12-10-100000_CreateFacturacionConexiones +
        // cuit_emisor de 2026-12-11-100700.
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

        $this->encrypter = new FacturacionConfiguracionEncrypterFake();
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

    public function testVistaEnmascaradaSinDescifrar(): void
    {
        // Un valor cifrado que no descifra (otra instalacion): la vista no debe
        // necesitar descifrarlo para decir que hay clave configurada.
        $this->db->table('facturacion_conexiones')->insert([
            'empresa_id' => 7,
            'base_url' => 'https://portal.example.test',
            'ambiente' => 'produccion',
            'api_key_cifrada' => '!!!valor-no-descifrable!!!',
            'timeout_segundos' => 45,
            'cuit_emisor' => '20233472035',
            'activo' => 1,
            'updated_at' => '2026-12-20 09:30:00',
        ]);

        $vista = (new CodeIgniterFacturacionConnectionSettings($this->db))->vista(7);

        self::assertNotNull($vista);
        self::assertSame('https://portal.example.test', $vista->baseUrl);
        self::assertSame('produccion', $vista->ambiente);
        self::assertSame(45, $vista->timeoutSegundos);
        self::assertSame('20233472035', $vista->cuitEmisor);
        self::assertTrue($vista->activo);
        self::assertTrue($vista->tieneApiKey);
        self::assertSame('2026-12-20 09:30:00', $vista->actualizadoEn);

        $volcado = (string) json_encode($vista->toArray());
        self::assertStringNotContainsString('no-descifrable', $volcado, 'Ni el valor cifrado viaja en la vista.');
        self::assertArrayNotHasKey('api_key', $vista->toArray());
        self::assertArrayNotHasKey('api_key_cifrada', $vista->toArray());
    }

    public function testVistaSinFilaYDeOtraEmpresaEsNull(): void
    {
        $settings = new CodeIgniterFacturacionConnectionSettings($this->db);

        self::assertNull($settings->vista(7));

        $settings->guardar(8, new ConexionFacturacionInput('https://portal.example.test', 'homologacion', 'clave-ocho', 60, null));

        self::assertNull($settings->vista(7), 'La conexion de otra empresa no se ve.');
        self::assertNotNull($settings->vista(8));
    }

    public function testGuardarCifraYElGatewayLaDescifra(): void
    {
        (new CodeIgniterFacturacionConnectionSettings($this->db))->guardar(
            7,
            new ConexionFacturacionInput('https://portal.example.test', 'homologacion', 'clave-secreta-siete', 45, '20233472035'),
        );

        $stored = $this->db->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray();
        self::assertNotNull($stored);
        self::assertStringNotContainsString('clave-secreta-siete', (string) $stored['api_key_cifrada'], 'Nunca en texto plano.');
        self::assertSame('clave-secreta-siete', $this->encrypter->decrypt((string) base64_decode((string) $stored['api_key_cifrada'], true)));
        self::assertSame(1, (int) $stored['activo']);
        self::assertNotNull($stored['created_at']);

        $connection = (new CodeIgniterFacturacionConnectionStore($this->db))->forCompany(7);
        self::assertNotNull($connection, 'El store del gateway lee lo que guardo la pantalla.');
        self::assertSame('clave-secreta-siete', $connection->apiKey);
        self::assertSame('20233472035', $connection->cuitEmisor);
    }

    public function testGuardarSinClaveYSinFilaPreviaFallaSinGuardarNada(): void
    {
        $this->expectException(DomainException::class);

        try {
            (new CodeIgniterFacturacionConnectionSettings($this->db))->guardar(
                7,
                new ConexionFacturacionInput('https://portal.example.test', 'homologacion', null, 60, null),
            );
        } finally {
            self::assertSame(0, $this->db->table('facturacion_conexiones')->countAllResults());
        }
    }

    public function testGuardarConClaveVaciaConservaLaCifradaYReactiva(): void
    {
        $settings = new CodeIgniterFacturacionConnectionSettings($this->db);
        $settings->guardar(7, new ConexionFacturacionInput('https://portal.example.test', 'homologacion', 'clave-original-siete', 60, '20233472035'));
        $cifradaOriginal = (string) $this->db->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray()['api_key_cifrada'];

        // Se inactiva por fuera (SQL de administracion) y se vuelve a guardar
        // sin clave y sin CUIT: conserva la clave, limpia el CUIT y reactiva.
        $this->db->table('facturacion_conexiones')->where('empresa_id', 7)->update(['activo' => 0]);

        $settings->guardar(7, new ConexionFacturacionInput('https://nuevo.example.test', 'produccion', null, 90, null));

        $stored = $this->db->table('facturacion_conexiones')->where('empresa_id', 7)->get()->getRowArray();
        self::assertSame($cifradaOriginal, (string) $stored['api_key_cifrada'], 'La clave cifrada se conserva intacta.');
        self::assertSame('https://nuevo.example.test', $stored['base_url']);
        self::assertSame(1, (int) $stored['activo'], 'Al actualizar vuelve a activo.');
        self::assertNull($stored['cuit_emisor'], 'CUIT vacio se limpia (asi lo muestra la pantalla).');
        self::assertSame(1, $this->db->table('facturacion_conexiones')->countAllResults(), 'Sigue habiendo una sola fila por empresa.');
    }

    public function testSiElEncrypterFallaElErrorNoExponeLaClave(): void
    {
        Services::injectMock('encrypter', new FacturacionConfiguracionEncrypterRotoFake());

        try {
            (new CodeIgniterFacturacionConnectionSettings($this->db))->guardar(
                7,
                new ConexionFacturacionInput('https://portal.example.test', 'homologacion', 'clave-que-no-debe-filtrarse', 60, null),
            );
            self::fail('Debió fallar al cifrar.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('No se pudo cifrar la clave', $exception->getMessage());
            self::assertStringNotContainsString('clave-que-no-debe-filtrarse', $exception->getMessage());
        }

        self::assertSame(0, $this->db->table('facturacion_conexiones')->countAllResults());
    }
}
