<?php

declare(strict_types=1);

use App\Application\Facturacion\FacturacionConnection;
use PHPUnit\Framework\TestCase;

/**
 * El secreto de la conexion no debe aparecer en volcados: un `var_dump` o
 * un `print_r` de diagnostico no pueden filtrar la API key en texto plano.
 */
final class FacturacionConnectionTest extends TestCase
{
    private const API_KEY = 'sk-test-facturacion-no-es-real';

    public function testLaApiKeyNoApareceEnPrintR(): void
    {
        $connection = new FacturacionConnection('https://portal.example.test', 'homologacion', self::API_KEY, 30);

        $volcado = print_r($connection, true);

        self::assertIsString($volcado);
        self::assertStringNotContainsString(self::API_KEY, $volcado);
        self::assertStringContainsString('***', $volcado);
    }

    public function testAceptaElCuitDelCertificadoDeOnceDigitos(): void
    {
        $connection = new FacturacionConnection(
            'https://portal.example.test',
            'homologacion',
            self::API_KEY,
            30,
            '20233472035',
        );

        self::assertSame('20233472035', $connection->cuitEmisor);
    }

    public function testRechazaUnCuitDeCertificadoInvalido(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FacturacionConnection(
            'https://portal.example.test',
            'homologacion',
            self::API_KEY,
            30,
            '2023347203',
        );
    }
}
