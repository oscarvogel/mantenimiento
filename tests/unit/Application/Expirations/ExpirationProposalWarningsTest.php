<?php

declare(strict_types=1);

use App\Application\Expirations\ExpirationProposalWarnings;
use PHPUnit\Framework\TestCase;

final class ExpirationProposalWarningsTest extends TestCase
{
    public function testRtoPlateMatchOnlyWarnsAboutTheConditionalDeadline(): void
    {
        $warnings = ExpirationProposalWarnings::fromExtraction([
            'patente_leida' => 'HWW968',
            'tipo_documento_texto' => 'RTO',
            'fecha_emision_leida' => '2026-12-02',
            'fecha_vencimiento_leida' => '2027-12-02',
            'plazo_condicional_leido' => '2027-01-02',
            'confianzas' => ['patente' => 0.98, 'fecha_vencimiento' => 0.95],
        ], 'HWW968', 'VTV / ITV');

        self::assertCount(1, $warnings);
        self::assertStringContainsString('02/01/2027', $warnings[0]);
        self::assertStringContainsString('dos fechas', $warnings[0]);
    }

    public function testDifferentPlateAndTypeAreWarningsNotBlocks(): void
    {
        $warnings = ExpirationProposalWarnings::fromExtraction([
            'patente_leida' => 'ZZZ999',
            'tipo_documento_texto' => 'Póliza de seguro',
            'fecha_emision_leida' => '2026-12-02',
            'fecha_vencimiento_leida' => '2027-12-02',
            'confianzas' => ['patente' => 0.95],
        ], 'HWW968', 'VTV / ITV');

        self::assertCount(2, $warnings);
        self::assertStringContainsString('ZZZ999', $warnings[0]);
        self::assertStringContainsString('no coincide', $warnings[0]);
        self::assertStringContainsString('otro tipo', $warnings[1]);
    }

    public function testLowConfidenceAndIncoherentDatesAreWarnings(): void
    {
        $warnings = ExpirationProposalWarnings::fromExtraction([
            'patente_leida' => 'HWW968',
            'tipo_documento_texto' => 'VTV',
            'fecha_emision_leida' => '2027-01-10',
            'fecha_vencimiento_leida' => '2027-01-02',
            'plazo_condicional_leido' => '2027-01-02',
            'confianzas' => ['patente' => 0.45, 'fecha_vencimiento' => 0.99],
        ], 'HWW968', 'VTV / ITV');

        self::assertCount(2, $warnings);
        self::assertStringContainsString('confianza baja', $warnings[0]);
        self::assertStringContainsString('patente (45%)', $warnings[0]);
        self::assertStringContainsString('incoherentes', $warnings[1]);
    }

    public function testManualExtractionWithoutIaDataHasNoWarnings(): void
    {
        self::assertSame([], ExpirationProposalWarnings::fromExtraction([], 'HWW968', 'VTV / ITV'));
    }
}
