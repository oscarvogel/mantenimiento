<?php

declare(strict_types=1);

namespace App\Domain\Measurement;

/**
 * Métodos de carga de la evidencia fotográfica de una lectura.
 *
 * Centraliza los valores persistidos en `lecturas_equipo_evidencias.metodo_carga`
 * para que el controlador, la revisión, los payloads y el comprobante hablen
 * del mismo contrato.
 */
final class ReadingEvidenceMethod
{
    public const AI_CONFIRMED = 'FOTO_IA_CONFIRMADA';
    public const AI_CORRECTED = 'FOTO_IA_CORREGIDA';
    public const MANUAL = 'FOTO_MANUAL';
    public const EVIDENCE_DOUBTFUL = 'FOTO_EVIDENCIA_DUDOSA';
}
