<?php

declare(strict_types=1);

namespace App\Application\Trips;

use App\Application\Identity\ActorContext;
use App\Application\Trips\Port\DriverAccountReadModel;
use DateTimeImmutable;
use DomainException;

/**
 * Detalle de la cuenta corriente de un chofer (etapa 1, solo consulta).
 *
 * Movimientos con saldo acumulado y filtro opcional por período. El saldo
 * actual no depende del filtro: «Saldo anterior» y «Saldo final del período»
 * se muestran aparte. Viajes abiertos, sin liquidar y pendientes de pago
 * quedan listados sin mezclarse con el saldo.
 */
final class GetDriverAccount
{
    public function __construct(private readonly DriverAccountReadModel $readModel)
    {
    }

    /** @return array<string,mixed> */
    public function execute(
        ActorContext $actor,
        int $driverId,
        ?string $from = null,
        ?string $to = null,
    ): array {
        $companyId = DriverAccountAccess::company($actor);
        $fromDate = $this->parseDate($from, 'desde');
        $toDate = $this->parseDate($to, 'hasta');
        if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
            throw new DomainException('La fecha desde no puede ser posterior a la fecha hasta.');
        }
        if ($driverId <= 0) {
            throw new DomainException('El chofer solicitado no existe o no está autorizado.');
        }

        $branchIds = DriverAccountAccess::branches($actor);
        if ($branchIds === []) {
            throw new DomainException('El chofer solicitado no existe o no está autorizado.');
        }
        $limited = $branchIds !== null;
        $data = $this->readModel->load($companyId, $branchIds);
        $accounts = DriverAccountLedger::build($data, $actor->hasPermission('viajes.ver'));
        $account = $accounts[$driverId] ?? null;
        if ($account === null) {
            throw new DomainException('El chofer solicitado no existe o no está autorizado.');
        }

        $previous = 0.0;
        $periodTotal = 0.0;
        $movements = [];
        foreach ($account['movements'] as $movement) {
            $date = (string) $movement['fecha'];
            $signed = $movement['direccion'] === 'A_FAVOR' ? $movement['importe_ars'] : -$movement['importe_ars'];
            if ($fromDate !== null && $date < $fromDate) {
                $previous = round($previous + $signed, 2);
                continue;
            }
            if ($toDate !== null && $date > $toDate) {
                continue;
            }
            $periodTotal = round($periodTotal + $signed, 2);
            $movements[] = $movement;
        }
        $final = round($previous + $periodTotal, 2);

        return [
            'driver' => $account['driver'],
            'current_balance_ars' => round((float) $account['saldo_ars'], 2),
            'previous_balance_ars' => $previous,
            'final_balance_ars' => $final,
            'movements' => $movements,
            'pending_payments' => $account['pending_payments'],
            'open_trips' => $account['open_trips'],
            'unsettled_trips' => $account['unsettled_trips'],
            'filters' => [
                'from' => $fromDate,
                'to' => $toDate,
            ],
            'limited_to_branches' => $limited,
        ];
    }

    private function parseDate(?string $raw, string $field): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            throw new DomainException('La fecha ' . $field . ' no es válida. Usá el formato AAAA-MM-DD.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException('La fecha ' . $field . ' no es válida. Usá el formato AAAA-MM-DD.');
        }

        return $date->format('Y-m-d');
    }
}
