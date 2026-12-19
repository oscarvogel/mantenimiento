<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

/**
 * Propuesta de extracción de la IA sobre la foto/PDF de un comprobante de
 * vencimiento (VTV/RTO, póliza, CRVL, SENASA, etc.). Es solo una propuesta:
 * el chofer la revisa y el responsable decide; nunca se persiste tal cual
 * sin revisión humana.
 */
final class ExpirationDocumentAnalysis
{
    /**
     * @param array<string, float> $confidences confianza 0..1 por campo
     */
    public function __construct(
        public readonly ?string $plate = null,
        public readonly ?string $documentTypeText = null,
        public readonly ?string $issuedDate = null,
        public readonly ?string $expiresDate = null,
        public readonly ?string $conditionalDeadline = null,
        public readonly ?string $documentNumber = null,
        public readonly ?string $issuer = null,
        public readonly ?string $result = null,
        public readonly ?string $sourceLanguage = null,
        public readonly array $confidences = [],
    ) {
    }

    public function confidenceFor(string $field): ?float
    {
        $value = $this->confidences[$field] ?? null;

        return is_numeric($value) ? max(0.0, min(1.0, (float) $value)) : null;
    }

    /** @return array<string, mixed> forma acotada para persistir como datos_extraccion */
    public function toExtractionArray(): array
    {
        return [
            'patente_leida' => $this->plate,
            'tipo_documento_texto' => $this->documentTypeText,
            'fecha_emision_leida' => $this->issuedDate,
            'fecha_vencimiento_leida' => $this->expiresDate,
            'plazo_condicional_leido' => $this->conditionalDeadline,
            'numero_documento_leido' => $this->documentNumber,
            'ente_emisor' => $this->issuer,
            'resultado_documento' => $this->result,
            'idioma_fuente' => $this->sourceLanguage,
            'confianzas' => $this->confidences,
        ];
    }
}
