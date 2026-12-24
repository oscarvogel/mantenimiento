<?php

declare(strict_types=1);

namespace App\Domain\Trips;

/**
 * Cálculo único de la liquidación del chofer de un viaje operativo.
 *
 * Lo usan el detalle administrativo del viaje ({@see \App\Application\Trips\GetOperationalTrip})
 * y la cuenta corriente del chofer (etapa de solo consulta). Es puro: no toca
 * base de datos, framework ni reloj.
 *
 * Reglas vigentes que conserva sin cambios:
 * - El porcentaje se resuelve solo cuando hay un chofer responsable: viaje,
 *   después maestro a la fecha de salida y al final el porcentaje por defecto
 *   de la empresa.
 * - La comisión se redondea por tramo y recién después se suma.
 * - Los otros haberes se filtran por el chofer cuando hay uno solo.
 * - Un gasto sin `pagado_por` usa `pagado_de_caja`.
 * - Los movimientos RETIRO cuentan dentro de lo entregado (y se informan
 *   aparte como adelantos de sueldo).
 * - Un viaje sin tramos tiene comisión cero si hay porcentaje.
 */
final class TripSettlementCalculator
{
    public const REASON_MULTIPLE_DRIVERS = 'Falta definir el reparto entre choferes';
    public const REASON_MISSING_PERCENTAGE = 'Falta el porcentaje del chofer';
    public const REASON_MISSING_BASIS = 'Falta la base de liquidación de algún tramo';

    /**
     * @param list<array<string,mixed>> $drivers Asignaciones CHOFER con `empleado_id`,
     *        `porcentaje_liquidacion`, `master_percentage` y `label`.
     * @param list<array<string,mixed>> $legs Tramos no anulados con `id` y `flete_liquidacion_ars`.
     * @param list<array<string,mixed>> $expenses Gastos no borrados con `importe_ars`, `pagado_por` y `pagado_de_caja`.
     * @param list<array<string,mixed>> $cashMovements Movimientos de caja no borrados con `tipo` e `importe_ars`.
     * @param list<array<string,mixed>> $otherEarnings Otros haberes no borrados con `empleado_id` e `importe_ars`.
     */
    public static function calculate(
        array $drivers,
        ?float $companyDefaultPercentage,
        array $legs,
        array $expenses,
        array $cashMovements,
        array $otherEarnings,
    ): TripSettlementCalculation {
        $drivers = array_values($drivers);
        $driversCount = count($drivers);
        $driverRow = $driversCount === 1 ? $drivers[0] : null;

        $percentage = null;
        $percentageSource = null;
        $driverId = null;
        $driverLabel = null;
        if ($driverRow !== null) {
            $resolved = DriverLiquidationPercentage::resolve(
                self::nullableFloat($driverRow['porcentaje_liquidacion'] ?? null),
                self::nullableFloat($driverRow['master_percentage'] ?? null),
                $companyDefaultPercentage,
            );
            $percentage = $resolved->value();
            $percentageSource = $resolved->source();
            $driverId = ($driverRow['empleado_id'] ?? null) === null ? null : (int) $driverRow['empleado_id'];
            $driverLabel = isset($driverRow['label']) ? (string) $driverRow['label'] : null;
        }

        $otherEarningsAmount = 0.0;
        foreach ($otherEarnings as $row) {
            if ($driverId !== null && (int) ($row['empleado_id'] ?? 0) !== $driverId) {
                continue;
            }
            $otherEarningsAmount += (float) ($row['importe_ars'] ?? 0);
        }

        $legCommissions = [];
        $commissions = [];
        $liquidationComplete = true;
        foreach ($legs as $index => $leg) {
            $legId = isset($leg['id']) && $leg['id'] !== null ? (int) $leg['id'] : (int) $index;
            $liquidation = ($leg['flete_liquidacion_ars'] ?? null) === null
                ? null
                : (float) $leg['flete_liquidacion_ars'];
            if ($liquidation === null) {
                $liquidationComplete = false;
            }
            $commission = $percentage === null || $liquidation === null
                ? null
                : round($liquidation * $percentage / 100, 2);
            $legCommissions[$legId] = $commission;
            if ($commission !== null) {
                $commissions[] = $commission;
            }
        }
        $totalCommission = $percentage === null || ! $liquidationComplete
            ? null
            : round(array_sum($commissions), 2);

        $driverExpenses = 0.0;
        $cashExpenses = 0.0;
        foreach ($expenses as $row) {
            $amount = (float) ($row['importe_ars'] ?? 0);
            $paidBy = (string) ($row['pagado_por'] ?? (($row['pagado_de_caja'] ?? false) ? 'CAJA' : 'EMPRESA'));
            if ($paidBy === 'CAJA') {
                $cashExpenses += $amount;
            } elseif ($paidBy === 'CHOFER') {
                $driverExpenses += $amount;
            }
        }
        $driverExpenses = round($driverExpenses, 2);
        $cashExpenses = round($cashExpenses, 2);

        $cashDelivered = 0.0;
        $cashReturned = 0.0;
        $advances = 0.0;
        foreach ($cashMovements as $row) {
            $amount = (float) ($row['importe_ars'] ?? 0);
            $type = (string) ($row['tipo'] ?? '');
            if ($type === TripCashMovement::DEVOLUCION) {
                $cashReturned += $amount;
            } else {
                $cashDelivered += $amount;
                if ($type === TripCashMovement::RETIRO) {
                    $advances += $amount;
                }
            }
        }
        $cashDelivered = round($cashDelivered, 2);
        $cashReturned = round($cashReturned, 2);
        $advances = round($advances, 2);
        $cashBalance = round($cashDelivered - $cashReturned - $cashExpenses, 2);
        $cash = round($cashBalance - $advances, 2);

        $settlement = null;
        $unavailableReason = null;
        if ($driversCount > 1) {
            $unavailableReason = self::REASON_MULTIPLE_DRIVERS;
        } elseif ($percentage === null) {
            $unavailableReason = self::REASON_MISSING_PERCENTAGE;
        } elseif (! $liquidationComplete) {
            $unavailableReason = self::REASON_MISSING_BASIS;
        } else {
            $settlement = new TripSettlement(
                (float) $totalCommission,
                $otherEarningsAmount,
                $driverExpenses,
                $cashExpenses,
                $cashDelivered,
                $cashReturned,
            );
        }

        return new TripSettlementCalculation(
            $settlement,
            $percentage,
            $percentageSource,
            $driverId,
            $driverLabel,
            $unavailableReason,
            $otherEarningsAmount,
            $legCommissions,
            $totalCommission,
            $driverExpenses,
            $advances,
            $cash,
        );
    }

    private static function nullableFloat(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
