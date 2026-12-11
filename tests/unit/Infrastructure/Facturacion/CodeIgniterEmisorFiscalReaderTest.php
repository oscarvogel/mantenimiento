<?php

declare(strict_types=1);

use App\Infrastructure\Facturacion\CodeIgniterEmisorFiscalReader;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use PHPUnit\Framework\TestCase;

/**
 * El lector del emisor fiscal siempre consulta la empresa del actor y solo
 * emisores activos. Un CUIT que no tiene 11 dígitos se trata como inexistente:
 * nunca se arma un QR fiscal con un dato inválido.
 */
final class CodeIgniterEmisorFiscalReaderTest extends TestCase
{
    private BaseConnection $database;

    protected function setUp(): void
    {
        if (! extension_loaded('sqlite3')) {
            $this->markTestSkipped('El lector del emisor requiere sqlite3.');
        }

        $this->database = Database::connect([
            'database' => ':memory:', 'DBDriver' => 'SQLite3', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);

        $this->database->query(
            'CREATE TABLE facturacion_emisores ('
            . 'id INTEGER PRIMARY KEY, empresa_id INTEGER NOT NULL, cuit VARCHAR(11) NOT NULL, '
            . 'razon_social VARCHAR(180) NOT NULL, nombre_fantasia VARCHAR(180) NULL, '
            . 'domicilio VARCHAR(240) NOT NULL, localidad VARCHAR(120) NOT NULL, '
            . 'provincia VARCHAR(120) NOT NULL, codigo_postal VARCHAR(20) NOT NULL, '
            . 'condicion_iva_id INT NOT NULL, ingresos_brutos VARCHAR(40) NULL, '
            . 'inicio_actividades DATE NULL, activo TINYINT DEFAULT 1)'
        );

        $this->database->table('facturacion_emisores')->insertBatch([
            $this->fila(4, '23280597864', 'PAWLUK DUBLIN, MARIELA ELISA', 'TSA', 1),
            $this->fila(5, '20111111112', 'Otra Empresa', 'Otra', 1),
            $this->fila(6, '20222222223', 'Inactiva', 'Inactiva', 0),
            $this->fila(7, '2023347203', 'CUIT inválido', 'Inválido', 1),
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
    }

    public function testDevuelveElEmisorDeLaEmpresaConSusDatosFiscales(): void
    {
        $emisor = (new CodeIgniterEmisorFiscalReader($this->database))->find(4);

        self::assertNotNull($emisor);
        self::assertSame('23280597864', $emisor->cuit);
        self::assertSame('PAWLUK DUBLIN, MARIELA ELISA', $emisor->razonSocial);
        self::assertSame('TSA', $emisor->nombreFantasia);
        self::assertSame('Concepción del Uruguay 2064', $emisor->domicilio);
        self::assertSame('Oberá', $emisor->localidad);
        self::assertSame('Misiones', $emisor->provincia);
        self::assertSame('3360', $emisor->codigoPostal);
        self::assertSame(1, $emisor->condicionIvaId);
        self::assertSame('9146718849', $emisor->ingresosBrutos);
        self::assertSame('2009-07-01', $emisor->inicioActividades);
    }

    public function testNoLeeElEmisorDeOtraEmpresa(): void
    {
        self::assertSame('20111111112', (new CodeIgniterEmisorFiscalReader($this->database))->find(5)?->cuit);
        self::assertNull((new CodeIgniterEmisorFiscalReader($this->database))->find(8));
    }

    public function testUnEmisorInactivoSeComportaComoInexistente(): void
    {
        self::assertNull((new CodeIgniterEmisorFiscalReader($this->database))->find(6));
    }

    public function testUnCuitInvalidoSeComportaComoInexistente(): void
    {
        self::assertNull((new CodeIgniterEmisorFiscalReader($this->database))->find(7));
    }

    /** @return array<string,mixed> */
    private function fila(int $empresaId, string $cuit, string $razonSocial, string $fantasia, int $activo): array
    {
        return [
            'empresa_id' => $empresaId,
            'cuit' => $cuit,
            'razon_social' => $razonSocial,
            'nombre_fantasia' => $fantasia,
            'domicilio' => 'Concepción del Uruguay 2064',
            'localidad' => 'Oberá',
            'provincia' => 'Misiones',
            'codigo_postal' => '3360',
            'condicion_iva_id' => 1,
            'ingresos_brutos' => '9146718849',
            'inicio_actividades' => '2009-07-01',
            'activo' => $activo,
        ];
    }
}
