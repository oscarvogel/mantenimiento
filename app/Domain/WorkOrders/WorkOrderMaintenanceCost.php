<?php

declare(strict_types=1);

namespace App\Domain\WorkOrders;

/**
 * Costo histórico congelado de una OT finalizada, visto desde el resultado
 * gerencial de viajes.
 *
 * La regla no estima importes:
 * - Si la OT quedó en cero, no se puede distinguir un cero informado de un
 *   monto omitido porque el cierre guarda `0.00` en ambos casos. Se informa
 *   como `SIN_MONTO` y nunca como mantenimiento gratuito.
 * - Si la OT está en moneda extranjera y no tiene `importe_ars` congelado, no
 *   se convierte con la cotización de hoy: se informa `SIN_CONVERSION`.
 * - Los repuestos solo se pueden restar cuando el desglose en ARS cierra
 *   contra el total. En moneda extranjera el desglose queda en la moneda
 *   original y no se usa para restar repuestos en pesos.
 */
final readonly class WorkOrderMaintenanceCost
{
    public const CALIDAD_COMPLETO = 'COMPLETO';
    public const CALIDAD_SIN_MONTO = 'SIN_MONTO';
    public const CALIDAD_SIN_CONVERSION = 'SIN_CONVERSION';
    public const CALIDAD_CONVERSION_INCONSISTENTE = 'CONVERSION_INCONSISTENTE';

    private function __construct(
        public int $orderId,
        public string $number,
        public int $equipmentId,
        public string $equipmentLabel,
        public int $branchId,
        public ?string $completedAt,
        public string $origin,
        public ?float $amountArs,
        public ?float $partsArs,
        public ?float $amountWithoutPartsArs,
        public bool $ambiguousZero,
        public bool $missingConversion,
        public ?string $currency,
        public ?float $originalAmount,
        public string $quality,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        $total = self::money($row['costo_total'] ?? 0);
        $labor = self::money($row['costo_mano_obra'] ?? 0);
        $parts = self::money($row['costo_repuestos'] ?? 0);
        $other = self::money($row['otros_costos'] ?? 0);
        $components = round($labor + $parts + $other, 2);

        $currency = strtoupper(trim((string) ($row['moneda_original'] ?? '')));
        $originalAmount = self::nullableMoney($row['importe_original'] ?? null);
        $amountArsSnapshot = self::nullableMoney($row['importe_ars'] ?? null);
        $isArs = $currency === '' || $currency === 'ARS';

        $amountArs = null;
        $ambiguousZero = false;
        $missingConversion = false;
        $quality = self::CALIDAD_COMPLETO;

        if ($amountArsSnapshot !== null) {
            if ($amountArsSnapshot > 0) {
                $amountArs = $amountArsSnapshot;
            } elseif ($originalAmount !== null && $originalAmount > 0) {
                // Hay un importe original pero su equivalente en ARS quedó en
                // cero: la conversión no es verificable.
                $missingConversion = true;
                $quality = self::CALIDAD_CONVERSION_INCONSISTENTE;
            } else {
                $ambiguousZero = true;
                $quality = self::CALIDAD_SIN_MONTO;
            }
        } elseif ($isArs) {
            if ($total > 0) {
                $amountArs = $total;
            } else {
                $ambiguousZero = true;
                $quality = self::CALIDAD_SIN_MONTO;
            }
        } else {
            $missingConversion = true;
            $quality = self::CALIDAD_SIN_CONVERSION;
        }

        // El desglose solo se considera confiable si está en ARS y sus
        // componentes cierran contra el total. Para una OT importada en
        // moneda extranjera los componentes están en la moneda original.
        $breakdownMatches = $isArs
            && abs($components - $total) <= 0.01
            && ($amountArsSnapshot === null || abs($amountArsSnapshot - $total) <= 0.01);
        $partsArs = $breakdownMatches ? $parts : null;
        $amountWithoutParts = $amountArs !== null && $partsArs !== null && $partsArs <= $amountArs + 0.01
            ? round(max(0.0, $amountArs - $partsArs), 2)
            : null;

        return new self(
            orderId: (int) ($row['id'] ?? 0),
            number: (string) ($row['numero'] ?? ''),
            equipmentId: (int) ($row['equipo_id'] ?? 0),
            equipmentLabel: (string) ($row['equipo_label'] ?? 'Equipo'),
            branchId: (int) ($row['sucursal_id'] ?? 0),
            completedAt: self::date($row['fecha_finalizacion'] ?? null),
            origin: strtoupper(trim((string) ($row['origen'] ?? ''))),
            amountArs: $amountArs === null ? null : round($amountArs, 2),
            partsArs: $partsArs === null ? null : round($partsArs, 2),
            amountWithoutPartsArs: $amountWithoutParts,
            ambiguousZero: $ambiguousZero,
            missingConversion: $missingConversion,
            currency: $currency === '' ? null : $currency,
            originalAmount: $originalAmount,
            quality: $quality,
        );
    }

    public function hasAmount(): bool
    {
        return $this->amountArs !== null;
    }

    public function hasPartsBreakdown(): bool
    {
        return $this->partsArs !== null;
    }

    public function canExcludeParts(): bool
    {
        return $this->amountWithoutPartsArs !== null;
    }

    public function isPreventive(): bool
    {
        return str_contains($this->origin, 'PREVENTIVO');
    }

    private static function money(mixed $value): float
    {
        return round(max(0.0, (float) ($value ?? 0)), 2);
    }

    private static function nullableMoney(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }

    private static function date(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));

        return $raw === '' ? null : substr($raw, 0, 10);
    }
}
