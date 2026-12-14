<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Tests\Support\ReadingControl\PhpSource;

final class PublicEquipmentReadingPlausibilityTest extends TestCase
{
    public function testQrPublicoAplicaSaltoKilometricoAntesDeAceptarLaConfirmacion(): void
    {
        $code = PhpSource::codeOf(APPPATH . 'Controllers/PublicEquipmentReadings.php');

        self::assertStringContainsString('use App\\Domain\\Assets\\SaltoKilometrico;', $code);
        self::assertStringContainsString('new SaltoKilometrico($currentKm, $kilometers)', $code);
        self::assertStringContainsString('implausible_jump', $code);

        $positionImplausible = strpos($code, 'esImplausible()');
        $positionConfirm = strpos($code, "getPost('confirm_large_jump')");
        self::assertIsInt($positionImplausible);
        self::assertIsInt($positionConfirm);
        self::assertLessThan(
            $positionConfirm,
            $positionImplausible,
            'El salto imposible debe rechazarse antes de evaluar la confirmación del aviso.',
        );
    }

    public function testAnalizarTambienDescartaDeteccionIaConSaltoImposible(): void
    {
        $code = PhpSource::codeOf(APPPATH . 'Controllers/PublicEquipmentReadings.php');

        self::assertStringContainsString('$detectedJumpImplausible', $code);
        self::assertStringContainsString("'ai_implausible'", $code);
    }

    public function testMensajesDeSaltoImposibleExistenEnEspanolYPortugues(): void
    {
        $controller = (new ReflectionClass(\App\Controllers\PublicEquipmentReadings::class))->newInstanceWithoutConstructor();
        $tr = static fn (string $locale, string $key): string => (new ReflectionMethod($controller, 'tr'))->invoke($controller, $locale, $key);

        foreach (['implausible_jump', 'ai_implausible'] as $key) {
            $es = $tr('ES', $key);
            $pt = $tr('PT', $key);
            self::assertNotSame($key, $es, "{$key} debe estar en español.");
            self::assertNotSame($key, $pt, "{$key} debe estar en portugués.");
            self::assertNotSame($es, $pt, "{$key} debe traducirse en ambos idiomas.");
        }
    }
}
