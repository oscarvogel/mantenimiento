<?php

declare(strict_types=1);

namespace App\Application\Expirations;

/**
 * Advertencias de la propuesta del chofer para el responsable. Son visibles
 * y quedan registradas, pero nunca bloquean el envío: decide el responsable
 * al revisar. Pura y testeable sin red ni base de datos.
 */
final class ExpirationProposalWarnings
{
    private const LOW_CONFIDENCE = 0.70;

    /**
     * @param array<string, mixed> $extraction extracción de la IA (puede ser [] en carga manual)
     * @return list<string>
     */
    public static function fromExtraction(array $extraction, string $equipmentPlate, string $expirationTypeName): array
    {
        $warnings = [];

        $readPlate = self::normalizePlate((string) ($extraction['patente_leida'] ?? ''));
        $expectedPlate = self::normalizePlate($equipmentPlate);
        if ($readPlate !== '' && $expectedPlate !== '' && $readPlate !== $expectedPlate) {
            $warnings[] = 'La patente leída en la foto ('
                . (string) ($extraction['patente_leida'] ?? '') . ') no coincide con la del equipo ('
                . trim($equipmentPlate) . ').';
        }

        $typeWarning = self::typeWarning(
            (string) ($extraction['tipo_documento_texto'] ?? ''),
            $expirationTypeName,
        );
        if ($typeWarning !== null) {
            $warnings[] = $typeWarning;
        }

        $lowFields = [];
        $confidences = is_array($extraction['confianzas'] ?? null) ? $extraction['confianzas'] : [];
        foreach ($confidences as $field => $value) {
            if (is_numeric($value) && (float) $value < self::LOW_CONFIDENCE) {
                $lowFields[] = (string) $field . ' (' . (int) round((float) $value * 100) . '%)';
            }
        }
        if ($lowFields !== []) {
            $warnings[] = 'La IA leyó algunos datos con confianza baja: ' . implode(', ', $lowFields)
                . '. Revisalos contra la foto.';
        }

        $issued = (string) ($extraction['fecha_emision_leida'] ?? '');
        $expires = (string) ($extraction['fecha_vencimiento_leida'] ?? '');
        if ($issued !== '' && $expires !== '' && $issued > $expires) {
            $warnings[] = 'Las fechas leídas son incoherentes: la emisión (' . self::dmy($issued)
                . ') es posterior al vencimiento leído (' . self::dmy($expires) . ').';
        }

        $conditional = (string) ($extraction['plazo_condicional_leido'] ?? '');
        if ($conditional !== '' && $conditional !== $expires) {
            $warnings[] = 'El documento muestra dos fechas: el vencimiento del campo principal ('
                . ($expires === '' ? 'no leído' : self::dmy($expires))
                . ') y un plazo al pie (' . self::dmy($conditional)
                . '). Revisá cuál corresponde antes de aprobar.';
        }

        return $warnings;
    }

    private static function typeWarning(string $readTypeText, string $expirationTypeName): ?string
    {
        $read = self::normalizeText($readTypeText);
        $expected = self::normalizeText($expirationTypeName);
        if ($read === '' || $expected === '') {
            return null;
        }

        $expectedGroup = self::groupOf($expected);
        $readGroup = self::groupOf($read);

        if ($expectedGroup !== null && $readGroup !== null) {
            return $expectedGroup === $readGroup
                ? null
                : 'El documento parece de otro tipo (' . trim($readTypeText)
                    . ') y el vencimiento a regularizar es «' . trim($expirationTypeName) . '».';
        }

        if (str_contains($read, $expected) || str_contains($expected, $read)) {
            return null;
        }

        return 'El tipo de documento leído («' . trim($readTypeText)
            . '») no coincide con el vencimiento a regularizar («' . trim($expirationTypeName) . '»).';
    }

    private static function groupOf(string $normalized): ?string
    {
        if (self::containsAny($normalized, ['vtv', 'itv', 'rto', 'revision tecnica', 'verificacion tecnica'])) {
            return 'vtv';
        }
        if (self::containsAny($normalized, ['poliza', 'seguro', 'cobertura'])) {
            return 'poliza';
        }
        if (self::containsAny($normalized, ['crvl', 'cedula de identificacion'])) {
            return 'crvl';
        }
        if (str_contains($normalized, 'senasa')) {
            return 'senasa';
        }

        return null;
    }

    /** @param list<string> $needles */
    private static function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains(' ' . $text . ' ', ' ' . $needle . ' ') || str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizePlate(string $plate): string
    {
        return mb_strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }

    private static function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', 'ü' => 'u',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ]);

        return (string) preg_replace('/[^a-z0-9]+/', ' ', $text);
    }

    private static function dmy(string $isoDate): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);

        return $date === false ? $isoDate : $date->format('d/m/Y');
    }
}
