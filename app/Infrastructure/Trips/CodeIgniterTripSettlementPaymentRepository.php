<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\Port\TripSettlementPaymentRepository;
use App\Domain\Trips\TripSettlementPayment;
use CodeIgniter\Database\BaseConnection;

final class CodeIgniterTripSettlementPaymentRepository implements TripSettlementPaymentRepository
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function activeForTrip(int $companyId, int $tripId): ?array
    {
        $row = $this->database->table('viaje_operativo_liquidaciones l')
            ->select('l.id, l.empresa_id, l.sucursal_id, l.viaje_id, l.empleado_id, l.fecha_pago, l.comision_ars, l.otros_haberes_ars, l.gastos_chofer_ars, l.anticipos_ars, l.caja_ars, l.total_ars, l.medio_pago_id, l.comprobante, l.observaciones, l.pagado_por, l.created_at, u.nombre AS pagado_por_nombre, m.nombre AS medio_pago')
            ->join('usuarios u', 'u.id = l.pagado_por', 'left')
            ->join('viajes_medios_pago m', 'm.id = l.medio_pago_id AND m.empresa_id = l.empresa_id', 'left')
            ->where('l.empresa_id', $companyId)
            ->where('l.viaje_id', $tripId)
            ->where('l.anulado_at', null)
            ->get()->getRowArray();

        return $row === null ? null : $this->normalize($row);
    }

    public function add(int $tripId, int $companyId, int $branchId, TripSettlementPayment $payment, int $actorUserId): int
    {
        $now = date('Y-m-d H:i:s');
        $inserted = $this->database->table('viaje_operativo_liquidaciones')->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'viaje_id' => $tripId,
            'empleado_id' => $payment->employeeId(),
            'fecha_pago' => $payment->paidAt()->format('Y-m-d H:i:s'),
            'comision_ars' => $this->decimal($payment->commission()),
            'otros_haberes_ars' => $this->decimal($payment->otherEarnings()),
            'gastos_chofer_ars' => $this->decimal($payment->driverExpenses()),
            'anticipos_ars' => $this->decimal($payment->advances()),
            'caja_ars' => $this->decimal($payment->cash()),
            'total_ars' => $this->decimal($payment->total()),
            'medio_pago_id' => $payment->paymentMethodId(),
            'comprobante' => $payment->receipt(),
            'observaciones' => $payment->notes(),
            'pagado_por' => $actorUserId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if (! $inserted) {
            throw new \RuntimeException('No se pudo registrar el pago de la liquidación.');
        }

        $id = (int) $this->database->insertID();
        if ($id <= 0) {
            throw new \RuntimeException('No se pudo registrar el pago de la liquidación.');
        }

        return $id;
    }

    public function void(int $paymentId, int $companyId, int $actorUserId, string $reason): bool
    {
        return $this->database->table('viaje_operativo_liquidaciones')
            ->where('id', $paymentId)
            ->where('empresa_id', $companyId)
            ->where('anulado_at', null)
            ->update([
                'anulado_at' => date('Y-m-d H:i:s'),
                'anulado_por' => $actorUserId,
                'motivo_anulacion' => mb_substr(trim($reason), 0, 500),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalize(array $row): array
    {
        foreach (['comision_ars', 'otros_haberes_ars', 'gastos_chofer_ars', 'anticipos_ars', 'caja_ars', 'total_ars'] as $field) {
            $row[$field] = (float) ($row[$field] ?? 0);
        }
        foreach (['id', 'empresa_id', 'sucursal_id', 'viaje_id', 'empleado_id', 'pagado_por'] as $field) {
            $row[$field] = (int) ($row[$field] ?? 0);
        }
        $row['medio_pago_id'] = $row['medio_pago_id'] === null ? null : (int) $row['medio_pago_id'];

        return $row;
    }

    private function decimal(float $value): string
    {
        return number_format($value, 4, '.', '');
    }
}
