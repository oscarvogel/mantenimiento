<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Domain\Trips\Trip;
use App\Domain\Trips\TripCashMovement;
use App\Domain\Trips\TripSettlementCalculator;

/**
 * Arma la cuenta corriente de cada chofer a partir de los datos por lotes.
 *
 * Cada viaje cae en un solo grupo:
 * - con pago activo: se usan los importes congelados del pago y su chofer;
 * - FINALIZADO sin pago y calculable: suma sus renglones al unique chofer;
 * - FINALIZADO sin pago y no calculable: va a «Sin liquidar» con motivo;
 * - PLANIFICADO o EN_CURSO: va a «Viajes abiertos» con caja hasta ahora;
 * - CANCELADO con movimientos de caja o gastos del chofer: «Sin liquidar»;
 * - CANCELADO sin movimientos: no aparece.
 *
 * No recalcula fórmulas propias: la liquidación sale de
 * {@see TripSettlementCalculator}; en los pagados se lee el desglose congelado.
 */
final class DriverAccountLedger
{
    public const REASON_CANCELLED_WITH_MONEY = 'Viaje cancelado con dinero sin rendir';

    /**
     * @param array<string,mixed> $data
     * @return array<int,array<string,mixed>> Cuentas indexadas por id de chofer.
     */
    public static function build(array $data, bool $withLinks = false): array
    {
        $companyDefault = isset($data['company_default_percentage'])
            ? (float) $data['company_default_percentage']
            : null;
        $accounts = [];
        foreach ($data['drivers'] ?? [] as $driver) {
            $id = (int) ($driver['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $nombre = (string) ($driver['nombre'] ?? '');
            $apellido = (string) ($driver['apellido'] ?? '');
            $full = trim($nombre . ' ' . $apellido);
            $accounts[$id] = [
                'driver' => [
                    'id' => $id,
                    'nombre' => $nombre,
                    'apellido' => $apellido,
                    'nombre_completo' => $full !== '' ? $full : ('Chofer #' . $id),
                    'documento' => $driver['documento'] ?? null,
                    'legajo' => $driver['legajo'] ?? null,
                    'activo' => (bool) ($driver['activo'] ?? true),
                    'dado_de_baja' => (bool) ($driver['dado_de_baja'] ?? false),
                    'fecha_baja' => $driver['fecha_baja'] ?? null,
                ],
                'saldo_ars' => 0.0,
                'movements' => [],
                'pending_payments' => [],
                'open_trips' => [],
                'unsettled_trips' => [],
                'last_payment_at' => null,
                'last_payment_ars' => null,
                '_last_payment_sort' => '',
            ];
        }

        foreach ($data['trips'] ?? [] as $trip) {
            $tripId = (int) ($trip['id'] ?? 0);
            if ($tripId <= 0) {
                continue;
            }
            $tripInfo = self::tripInfo($trip) + self::links($tripId, $withLinks);
            $payment = $trip['payment'] ?? null;
            if (is_array($payment)) {
                self::applyPaidTrip($accounts, $tripInfo, $payment, $withLinks);
                continue;
            }

            $status = (string) ($trip['estado'] ?? '');
            $drivers = array_values($trip['drivers'] ?? []);
            $accountDriverIds = self::uniqueDriverIds($drivers);

            if ($status === Trip::FINALIZADO) {
                if (count($drivers) > 1) {
                    foreach ($accountDriverIds as $driverId) {
                        self::addUnsettled($accounts, $driverId, $tripInfo, TripSettlementCalculator::REASON_MULTIPLE_DRIVERS, $withLinks);
                    }
                    continue;
                }
                if ($drivers === []) {
                    continue;
                }
                $calculation = TripSettlementCalculator::calculate(
                    $drivers,
                    $companyDefault,
                    $trip['legs'] ?? [],
                    $trip['expenses'] ?? [],
                    $trip['cash_movements'] ?? [],
                    $trip['other_earnings'] ?? [],
                );
                $driverId = $calculation->driverId();
                if ($driverId === null || $driverId <= 0 || ! isset($accounts[$driverId])) {
                    continue;
                }
                if (! $calculation->isCalculable()) {
                    self::addUnsettled(
                        $accounts,
                        $driverId,
                        $tripInfo,
                        $calculation->unavailableReason() ?? TripSettlementCalculator::REASON_MISSING_PERCENTAGE,
                        $withLinks,
                    );
                    continue;
                }
                self::applyFinalizedCalculableTrip($accounts[$driverId], $tripInfo, $calculation, $withLinks);
                continue;
            }

            if (in_array($status, [Trip::PLANIFICADO, Trip::EN_CURSO], true)) {
                $summary = self::openTripSummary($trip);
                foreach ($accountDriverIds as $driverId) {
                    if (! isset($accounts[$driverId])) {
                        continue;
                    }
                    $accounts[$driverId]['open_trips'][] = $tripInfo + $summary + self::links($tripId, $withLinks);
                }
                continue;
            }

            if ($status === Trip::CANCELADO && self::cancelledTripHasMoney($trip)) {
                foreach ($accountDriverIds as $driverId) {
                    self::addUnsettled($accounts, $driverId, $tripInfo, self::REASON_CANCELLED_WITH_MONEY, $withLinks);
                }
            }
        }

        foreach ($accounts as &$account) {
            usort($account['movements'], static function (array $a, array $b): int {
                return [$a['fecha'], $a['viaje_id'], $a['numero_renglon']]
                    <=> [$b['fecha'], $b['viaje_id'], $b['numero_renglon']];
            });
            $running = 0.0;
            foreach ($account['movements'] as &$movement) {
                $signed = $movement['direccion'] === 'A_FAVOR' ? $movement['importe_ars'] : -$movement['importe_ars'];
                $running = round($running + $signed, 2);
                $movement['saldo_ars'] = $running;
            }
            unset($movement);
            $account['saldo_ars'] = $running;
            foreach (['pending_payments', 'open_trips', 'unsettled_trips'] as $listKey) {
                usort($account[$listKey], static function (array $a, array $b): int {
                    return [$a['fecha'], $a['viaje_id']] <=> [$b['fecha'], $b['viaje_id']];
                });
            }
            unset($account['_last_payment_sort']);
        }
        unset($account);

        return $accounts;
    }

    /** @param array<string,array<string,mixed>> $accounts */
    private static function applyPaidTrip(array &$accounts, array $tripInfo, array $payment, bool $withLinks): void
    {
        $driverId = (int) ($payment['empleado_id'] ?? 0);
        if ($driverId <= 0 || ! isset($accounts[$driverId])) {
            return;
        }
        $detail = $tripInfo;
        $linkFields = self::links((int) $tripInfo['viaje_id'], $withLinks);
        $lines = [];
        $paymentDate = trim((string) ($payment['fecha_pago'] ?? ''));
        if ($paymentDate === '' || str_starts_with($paymentDate, '0000-00-00')) {
            $paymentDate = (string) $detail['fecha'];
        } else {
            $paymentDate = substr($paymentDate, 0, 10);
        }
        $add = static function (int $row, string $concept, float $signed, array $extra = [], ?string $date = null) use (&$lines, $detail, $linkFields): void {
            $rounded = round($signed, 2);
            if (abs($rounded) < 0.005) {
                return;
            }
            $lines[] = [
                'fecha' => $date ?? $detail['fecha'],
                'viaje_id' => $detail['viaje_id'],
                'viaje_numero' => $detail['viaje_numero'],
                'numero_renglon' => $row,
                'concepto' => $concept,
                'importe_ars' => round(abs($rounded), 2),
                'direccion' => $rounded > 0 ? 'A_FAVOR' : 'EN_CONTRA',
            ] + $linkFields + $extra;
        };

        $commission = round((float) ($payment['comision_ars'] ?? 0), 2);
        $otherEarnings = round((float) ($payment['otros_haberes_ars'] ?? 0), 2);
        $driverExpenses = round((float) ($payment['gastos_chofer_ars'] ?? 0), 2);
        $advances = round((float) ($payment['anticipos_ars'] ?? 0), 2);
        $cash = round((float) ($payment['caja_ars'] ?? 0), 2);
        $total = round((float) ($payment['total_ars'] ?? 0), 2);

        $add(1, 'Comisión', $commission);
        $add(2, 'Otros haberes', $otherEarnings);
        $add(3, 'Gastos que pagó el chofer', $driverExpenses);
        $add(4, 'Adelantos de sueldo', -$advances);
        $add(5, 'Caja del viaje', -$cash);
        if (abs($total) >= 0.005) {
            $paymentExtra = [
                'pago_id' => isset($payment['id']) ? (int) $payment['id'] : null,
                'fecha_pago' => $payment['fecha_pago'] ?? null,
                'medio_pago' => $payment['medio_pago'] ?? null,
                'comprobante' => $payment['comprobante'] ?? null,
            ];
            if ($total > 0) {
                $add(6, 'Pago', -$total, $paymentExtra, $paymentDate);
            } else {
                $add(6, 'Saldo a favor de la empresa cancelado', -$total, $paymentExtra, $paymentDate);
            }
        }

        foreach ($lines as $line) {
            $accounts[$driverId]['movements'][] = $line;
        }

        $paidAt = (string) ($payment['fecha_pago'] ?? '');
        if ($paidAt !== '') {
            $sort = $paidAt . '-' . str_pad((string) (int) ($payment['id'] ?? 0), 12, '0', STR_PAD_LEFT);
            if ($sort > $accounts[$driverId]['_last_payment_sort']) {
                $accounts[$driverId]['_last_payment_sort'] = $sort;
                $accounts[$driverId]['last_payment_at'] = $paidAt;
                $accounts[$driverId]['last_payment_ars'] = $total;
            }
        }
    }

    /** @param array<string,mixed> $account */
    private static function applyFinalizedCalculableTrip(
        array &$account,
        array $tripInfo,
        \App\Domain\Trips\TripSettlementCalculation $calculation,
        bool $withLinks,
    ): void {
        $settlement = $calculation->settlement();
        if ($settlement === null) {
            return;
        }
        $detail = $tripInfo + self::links((int) $tripInfo['viaje_id'], $withLinks);
        $add = static function (int $row, string $concept, float $signed) use (&$account, $detail): void {
            $rounded = round($signed, 2);
            if (abs($rounded) < 0.005) {
                return;
            }
            $account['movements'][] = [
                'fecha' => $detail['fecha'],
                'viaje_id' => $detail['viaje_id'],
                'viaje_numero' => $detail['viaje_numero'],
                'numero_renglon' => $row,
                'concepto' => $concept,
                'importe_ars' => round(abs($rounded), 2),
                'direccion' => $rounded > 0 ? 'A_FAVOR' : 'EN_CONTRA',
            ] + $detail;
        };

        $add(1, 'Comisión', $settlement->commission());
        $add(2, 'Otros haberes', $settlement->otherEarnings());
        $add(3, 'Gastos que pagó el chofer', $settlement->driverExpenses());
        $add(4, 'Adelantos de sueldo', -$calculation->advances());
        $add(5, 'Caja del viaje', -$calculation->cash());

        if (abs($settlement->total()) >= 0.005) {
            $account['pending_payments'][] = $tripInfo + self::links((int) $tripInfo['viaje_id'], $withLinks) + [
                'total_ars' => $settlement->total(),
            ];
        }
    }

    /** @param array<string,array<string,mixed>> $accounts */
    private static function addUnsettled(array &$accounts, int $driverId, array $tripInfo, string $reason, bool $withLinks): void
    {
        if ($driverId <= 0 || ! isset($accounts[$driverId])) {
            return;
        }
        $accounts[$driverId]['unsettled_trips'][] = $tripInfo + self::links((int) $tripInfo['viaje_id'], $withLinks) + [
            'motivo' => $reason,
        ];
    }

    /**
     * @param list<array<string,mixed>> $drivers
     * @return list<int>
     */
    private static function uniqueDriverIds(array $drivers): array
    {
        $ids = [];
        foreach ($drivers as $driver) {
            $raw = $driver['empleado_id'] ?? null;
            if ($raw === null || ! is_numeric($raw)) {
                continue;
            }
            $id = (int) $raw;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /** @param array<string,mixed> $trip @return array<string,string> */
    private static function openTripSummary(array $trip): array
    {
        $delivered = 0.0;
        $returned = 0.0;
        foreach ($trip['cash_movements'] ?? [] as $row) {
            $amount = (float) ($row['importe_ars'] ?? 0);
            if ((string) ($row['tipo'] ?? '') === TripCashMovement::DEVOLUCION) {
                $returned += $amount;
            } else {
                $delivered += $amount;
            }
        }
        $spent = 0.0;
        foreach ($trip['expenses'] ?? [] as $row) {
            $paidBy = (string) ($row['pagado_por'] ?? (($row['pagado_de_caja'] ?? false) ? 'CAJA' : 'EMPRESA'));
            if ($paidBy === 'CAJA') {
                $spent += (float) ($row['importe_ars'] ?? 0);
            }
        }

        return [
            'entregado_ars' => round($delivered, 2),
            'devuelto_ars' => round($returned, 2),
            'gastado_ars' => round($spent, 2),
        ];
    }

    /** @param array<string,mixed> $trip */
    private static function cancelledTripHasMoney(array $trip): bool
    {
        if (($trip['cash_movements'] ?? []) !== []) {
            return true;
        }
        foreach ($trip['expenses'] ?? [] as $row) {
            $paidBy = (string) ($row['pagado_por'] ?? (($row['pagado_de_caja'] ?? false) ? 'CAJA' : 'EMPRESA'));
            if ($paidBy === 'CHOFER') {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $trip @return array<string,mixed> */
    private static function tripInfo(array $trip): array
    {
        $date = self::tripDate($trip);
        $status = (string) ($trip['estado'] ?? '');

        return [
            'viaje_id' => (int) ($trip['id'] ?? 0),
            'viaje_numero' => (int) ($trip['numero'] ?? 0),
            'estado' => $status,
            'fecha' => $date,
        ];
    }

    /** @param array<string,mixed> $trip */
    public static function tripDate(array $trip): string
    {
        foreach (['fecha_regreso_real', 'fecha_salida_real', 'fecha_salida_planificada'] as $key) {
            $value = trim((string) ($trip[$key] ?? ''));
            if ($value !== '' && ! str_starts_with($value, '0000-00-00')) {
                return substr($value, 0, 10);
            }
        }

        return '';
    }

    /** @return array<string,string> */
    private static function links(int $tripId, bool $withLinks): array
    {
        if (! $withLinks) {
            return [];
        }

        return [
            'trip_url' => base_url('viajes/operativos/' . $tripId),
            'settlement_url' => base_url('viajes/operativos/' . $tripId . '/liquidacion-chofer'),
        ];
    }
}
