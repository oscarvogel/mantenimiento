<?php

declare(strict_types=1);

use App\Application\Measurement\OdometerImageAnalysis;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadingControl\PhpSource;

final class PublicEquipmentDoubtfulEvidenceTest extends TestCase
{
    public function testOnlyOdometerNotVisibleIsTreatedAsDoubtfulEvidence(): void
    {
        $controller = (new ReflectionClass(\App\Controllers\PublicEquipmentReadings::class))->newInstanceWithoutConstructor();
        $isDoubtful = static fn (?OdometerImageAnalysis $analysis): bool => (bool) (new ReflectionMethod($controller, 'isDoubtfulEvidence'))->invoke($controller, $analysis);

        self::assertFalse($isDoubtful(null));
        self::assertFalse($isDoubtful(new OdometerImageAnalysis(1000, 0.9, true, null, true, null)));

        foreach (['NOT_DASHBOARD', 'TRIP_ONLY', 'TOO_BLURRY', 'OTHER', null] as $reason) {
            self::assertFalse(
                $isDoubtful(new OdometerImageAnalysis(null, 0.2, false, null, false, $reason)),
                'Solo ODOMETER_NOT_VISIBLE deja de bloquear.',
            );
        }

        self::assertTrue($isDoubtful(new OdometerImageAnalysis(null, 0.2, false, null, false, 'ODOMETER_NOT_VISIBLE')));
    }

    public function testAnalyzeStagesDoubtfulEvidenceAndReturnsNonBlockingWarning(): void
    {
        $code = PhpSource::codeOf(APPPATH . 'Controllers/PublicEquipmentReadings.php');
        $analyzeStart = strpos($code, 'public function analyze');
        $storeStart = strpos($code, 'public function store');
        self::assertIsInt($analyzeStart);
        self::assertIsInt($storeStart);
        $analyzeCode = substr($code, $analyzeStart, $storeStart - $analyzeStart);

        self::assertStringContainsString('$evidenceDoubtful = $this->isDoubtfulEvidence($analysis)', $analyzeCode);
        self::assertStringContainsString('$analysis === null || $analysis->evidenceValid || $evidenceDoubtful', $analyzeCode);
        self::assertStringContainsString("'evidenceDoubtful' => \$evidenceDoubtful", $analyzeCode);
        self::assertStringContainsString("'aiOdometerNotFound' => \$evidenceDoubtful", $analyzeCode);
        self::assertStringContainsString("'warning' => \$evidenceDoubtful", $analyzeCode);
        self::assertStringContainsString("'ai_odometer_not_found'", $analyzeCode);
        self::assertStringContainsString('! $evidenceDoubtful', $analyzeCode);
        self::assertStringContainsString("'evidencia_valida_ia' => \$analysis?->evidenceValid ?? true", $analyzeCode);
        self::assertStringContainsString("'motivo_invalido_ia' => \$analysis?->invalidReason", $analyzeCode);
    }

    public function testStoreAllowsOnlyDoubtfulEvidenceAndSavesNewMethodAndStatus(): void
    {
        $code = PhpSource::codeOf(APPPATH . 'Controllers/PublicEquipmentReadings.php');
        $storeStart = strpos($code, 'public function store');
        self::assertIsInt($storeStart);
        $storeCode = substr($code, $storeStart);

        self::assertStringContainsString('$evidenceDoubtful = $this->isDoubtfulEvidence($aiAnalysis)', $storeCode);
        self::assertStringContainsString('! $aiAnalysis->evidenceValid && ! $evidenceDoubtful', $storeCode);
        self::assertStringContainsString("self::AI_STATUS_EVIDENCE_DOUBTFUL", $storeCode);
        self::assertStringContainsString("'EVIDENCIA_DUDOSA'", $code);
        self::assertStringContainsString('ReadingEvidenceMethod::EVIDENCE_DOUBTFUL', $storeCode);
        self::assertStringContainsString('! $evidenceDoubtful && $this->shouldAlertAiDiscrepancy', $storeCode);
        self::assertStringContainsString("'metodo_carga' => \$method", $storeCode);
        self::assertStringContainsString("'estado_ia' => \$aiStatus", $storeCode);
    }

    public function testDoubtfulEvidenceTextsExistInSpanishAndPortuguese(): void
    {
        $controller = (new ReflectionClass(\App\Controllers\PublicEquipmentReadings::class))->newInstanceWithoutConstructor();
        $tr = static fn (string $locale, string $key): string => (string) (new ReflectionMethod($controller, 'tr'))->invoke($controller, $locale, $key);
        $labels = static fn (string $locale): array => (array) (new ReflectionMethod($controller, 'labels'))->invoke($controller, $locale);

        $es = $tr('ES', 'ai_odometer_not_found');
        $pt = $tr('PT', 'ai_odometer_not_found');

        self::assertSame('No pudimos encontrar el kilometraje en la foto. Escribilo a mano: la foto queda guardada para que la revisen.', $es);
        self::assertNotSame('ai_odometer_not_found', $pt);
        self::assertNotSame($es, $pt);
        self::assertSame($es, $labels('ES')['ai_odometer_not_found']);
        self::assertSame($pt, $labels('PT')['ai_odometer_not_found']);
    }

    public function testViewShowsDoubtfulEvidenceAsNonBlockingWarning(): void
    {
        $view = (string) file_get_contents(APPPATH . 'Views/public_equipment/reading.php');

        self::assertStringContainsString('payload.aiOdometerNotFound || payload.evidenceDoubtful', $view);
        self::assertStringContainsString("status.classList.remove('error')", $view);
        self::assertStringContainsString('payload.warning || text.ai_odometer_not_found', $view);
        self::assertStringContainsString('payload.evidenceValid === false && payload.evidenceError', $view);
    }

    public function testReviewTargetAndPayloadsIncludeDoubtfulEvidence(): void
    {
        $target = (string) file_get_contents(APPPATH . 'Application/Measurement/ReadingEvidenceReviewTarget.php');
        $review = (string) file_get_contents(APPPATH . 'Application/Measurement/ReviewReadingEvidence.php');
        $readingControl = (string) file_get_contents(APPPATH . 'Presentation/ReadingControl/ReadingControlPayload.php');
        $operations = (string) file_get_contents(APPPATH . 'Presentation/OperationsPayload.php');

        self::assertStringContainsString('public function needsReview(): bool', $target);
        self::assertStringContainsString('ReadingEvidenceMethod::EVIDENCE_DOUBTFUL', $target);
        self::assertStringContainsString('$target->needsReview()', $review);
        self::assertStringContainsString('La evidencia no requiere revisión.', $review);
        self::assertStringContainsString('ReadingEvidenceMethod::EVIDENCE_DOUBTFUL', $readingControl);
        self::assertStringContainsString('ReadingEvidenceMethod::EVIDENCE_DOUBTFUL', $operations);
    }
}
