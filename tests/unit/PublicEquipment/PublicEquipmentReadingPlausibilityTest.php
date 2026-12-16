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

        foreach (['implausible_jump', 'ai_implausible', 'km_six_digits'] as $key) {
            $es = $tr('ES', $key);
            $pt = $tr('PT', $key);
            self::assertNotSame($key, $es, "{$key} debe estar en español.");
            self::assertNotSame($key, $pt, "{$key} debe estar en portugués.");
            self::assertNotSame($es, $pt, "{$key} debe traducirse en ambos idiomas.");
        }
    }

    public function testControladorReconstruyeSeisDigitosEnAnalisisYEnPost(): void
    {
        $code = PhpSource::codeOf(APPPATH . 'Controllers/PublicEquipmentReadings.php');

        self::assertStringContainsString('use App\\Domain\\Measurement\\OdometroSinMillon;', $code);
        self::assertSame(
            2,
            substr_count($code, 'new OdometroSinMillon('),
            'La reconstrucción debe usarse en analyze() y en store().',
        );

        $analyzeStart = strpos($code, 'public function analyze');
        $storeStart = strpos($code, 'public function store');
        self::assertIsInt($analyzeStart);
        self::assertIsInt($storeStart);
        $analyzeCode = substr($code, $analyzeStart, $storeStart - $analyzeStart);
        $storeCode = substr($code, $storeStart);

        self::assertStringContainsString('new OdometroSinMillon(', $analyzeCode);
        self::assertStringContainsString('kilometrosReconstruidos', $analyzeCode);
        self::assertStringContainsString('km_visible_ia', $analyzeCode);

        self::assertStringContainsString('new OdometroSinMillon(', $storeCode);
        $positionReconstruction = strpos($storeCode, 'new OdometroSinMillon(');
        $positionKmLower = strpos($storeCode, "'km_lower'");
        self::assertIsInt($positionReconstruction);
        self::assertIsInt($positionKmLower);
        self::assertLessThan(
            $positionKmLower,
            $positionReconstruction,
            'La reconstrucción de 6 dígitos debe evaluarse antes de lanzar km_lower.',
        );
        self::assertStringContainsString('km_six_digits', $storeCode);
        self::assertStringContainsString("oldPost['kilometers']", $storeCode);
    }

    public function testVistaYEtiquetasDeReconstruccionExistenEnEspanolYPortugues(): void
    {
        $view = (string) file_get_contents(APPPATH . 'Views/public_equipment/reading.php');
        self::assertStringContainsString('payload.kilometrosReconstruidos', $view);
        self::assertStringContainsString('text.ai_reconstructed', $view);

        $controller = (new ReflectionClass(\App\Controllers\PublicEquipmentReadings::class))->newInstanceWithoutConstructor();
        $labels = static fn (string $locale): array => (new ReflectionMethod($controller, 'labels'))->invoke($controller, $locale);

        $es = $labels('ES');
        $pt = $labels('PT');
        self::assertArrayHasKey('ai_reconstructed', $es);
        self::assertArrayHasKey('ai_reconstructed', $pt);
        self::assertNotSame('ai_reconstructed', $es['ai_reconstructed']);
        self::assertNotSame('ai_reconstructed', $pt['ai_reconstructed']);
        self::assertNotSame($es['ai_reconstructed'], $pt['ai_reconstructed']);
    }
}
