<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\Port\TripLegInvoiceStore;
use App\Application\Trips\Port\TripLegRepository;
use App\Domain\Trips\TripLeg;
use App\Domain\Trips\TripLegAmount;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

final class CodeIgniterTripLegRepository implements TripLegRepository, TripLegInvoiceStore
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function add(int $companyId, int $branchId, int $tripId, TripLeg $leg, int $actorUserId): int
    {
        if ($companyId <= 0 || $branchId <= 0 || $tripId <= 0) {
            throw new RuntimeException('No se puede agregar un tramo sin identificar empresa, sucursal y viaje.');
        }

        $next = $this->database->query(
            'SELECT COALESCE(MAX(orden), 0) + 1 AS next_order FROM ' . $this->database->prefixTable('viaje_operativo_tramos')
            . ' WHERE empresa_id = ? AND viaje_id = ?',
            [$companyId, $tripId],
        )->getRowArray();
        $order = (int) ($next['next_order'] ?? 1);
        $now = date('Y-m-d H:i:s');

        $inserted = $this->database->table('viaje_operativo_tramos')->insert([
            'viaje_id' => $tripId,
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'orden' => $order,
            ...$this->payload($leg),
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => $actorUserId,
            'updated_by' => $actorUserId,
        ]);
        if (! $inserted) {
            throw new RuntimeException('No se pudo guardar el tramo del viaje.');
        }

        $id = (int) $this->database->insertID();
        if ($id <= 0) {
            throw new RuntimeException('No se pudo guardar el tramo del viaje.');
        }

        return $id;
    }

    public function update(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId): void
    {
        $this->persist($companyId, $branchId, $tripId, $legId, $leg, $actorUserId, 'EDICION', null);
    }

    public function correct(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $reason): void
    {
        $this->persist($companyId, $branchId, $tripId, $legId, $leg, $actorUserId, 'CORRECCION', $reason);
    }

    public function hasInvoice(int $companyId, int $tripId, int $legId): bool
    {
        return $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('flete_facturacion IS NOT NULL', null, false)
            ->countAllResults() > 0;
    }

    public function updateInvoice(
        int $companyId,
        int $branchId,
        int $tripId,
        int $legId,
        TripLegAmount $invoice,
        int $actorUserId,
        ?string $reason,
    ): void {
        if ($companyId <= 0 || $branchId <= 0 || $tripId <= 0 || $legId <= 0) {
            throw new RuntimeException('No se puede cargar el flete de facturación sin identificar empresa, sucursal, viaje y tramo.');
        }

        $before = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('anulado_at', null)
            ->get()->getRowArray();
        if ($before === null) {
            throw new RuntimeException('No se pudo cargar el flete de facturación del tramo.');
        }

        $now = date('Y-m-d H:i:s');
        $changes = [
            ...$this->invoicePayload($invoice),
            'updated_at' => $now,
            'updated_by' => $actorUserId,
        ];
        // Un tramo viejo puede heredar la moneda o la cotización de facturación
        // para la liquidación: se fijan antes de que cambien.
        if (trim((string) ($before['moneda_liquidacion'] ?? '')) === '') {
            $changes['moneda_liquidacion'] = $before['moneda'];
        }
        if (($before['cotizacion_liquidacion'] ?? null) === null) {
            $changes['cotizacion_liquidacion'] = $before['cotizacion'];
        }

        $updated = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('anulado_at', null)
            ->update($changes);
        if (! $updated) {
            throw new RuntimeException('No se pudo cargar el flete de facturación del tramo.');
        }

        $after = array_merge($before, $changes);
        if ($reason !== null) {
            $after['motivo_correccion'] = $reason;
        }
        $this->audit($companyId, $branchId, $tripId, $legId, $reason === null ? 'EDICION' : 'CORRECCION', $before, $after, $actorUserId, $now);
    }

    private function persist(int $companyId, int $branchId, int $tripId, int $legId, TripLeg $leg, int $actorUserId, string $action, ?string $reason): void
    {
        if ($companyId <= 0 || $branchId <= 0 || $tripId <= 0 || $legId <= 0) {
            throw new RuntimeException('No se puede actualizar un tramo sin identificar empresa, sucursal, viaje y tramo.');
        }

        $before = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->get()->getRowArray();
        if ($before === null) {
            throw new RuntimeException('No se pudo actualizar el tramo del viaje.');
        }
        $now = date('Y-m-d H:i:s');
        $changes = [
            'sucursal_id' => $branchId,
            ...$this->payload($leg),
            'updated_at' => $now,
            'updated_by' => $actorUserId,
        ];

        $updated = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->update($changes);
        if (! $updated) {
            throw new RuntimeException('No se pudo actualizar el tramo del viaje.');
        }

        $after = array_merge($before, $changes);
        if ($reason !== null) {
            $after['motivo_correccion'] = $reason;
        }
        $this->audit($companyId, $branchId, $tripId, $legId, $action, $before, $after, $actorUserId, $now);
    }

    /**
     * Deja asentado quién cambió el tramo y qué valía antes: el tramo lleva
     * los fletes y el acuerdo con el chofer, que son la base de la
     * liquidación.
     *
     * @param array<string,mixed> $before
     * @param array<string,mixed> $after
     */
    private function audit(int $companyId, int $branchId, int $tripId, int $legId, string $action, array $before, array $after, int $actorUserId, string $at): void
    {
        $inserted = $this->database->table('viaje_operativo_movimientos_auditoria')->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'viaje_id' => $tripId,
            'movimiento_tipo' => 'TRAMO',
            'movimiento_id' => $legId,
            'accion' => $action,
            'datos_anteriores' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'datos_nuevos' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'usuario_id' => $actorUserId,
            'created_at' => $at,
        ]);
        if (! $inserted) {
            throw new RuntimeException('No se pudo registrar la auditoría del tramo.');
        }
    }

    public function belongsToTrip(int $companyId, int $tripId, int $legId): bool
    {
        return $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('anulado_at', null)
            ->countAllResults() > 0;
    }

    public function isAnnulled(int $companyId, int $tripId, int $legId): bool
    {
        return $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('anulado_at IS NOT NULL', null, false)
            ->countAllResults() > 0;
    }

    public function ordersWithMissingLiquidation(int $companyId, int $tripId): array
    {
        $rows = $this->database->table('viaje_operativo_tramos')
            ->select('orden')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('anulado_at', null)
            ->where('flete_liquidacion', null)
            ->orderBy('orden', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['orden'], $rows);
    }

    public function ordersWithMissingEndDate(int $companyId, int $tripId): array
    {
        $rows = $this->database->table('viaje_operativo_tramos')
            ->select('orden')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('anulado_at', null)
            ->groupStart()
            ->where('fecha_fin', null)
            ->orWhere('fecha_fin <', '1000-01-01')
            ->groupEnd()
            ->orderBy('orden', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['orden'], $rows);
    }

    public function completeEndDate(
        int $companyId,
        int $branchId,
        int $tripId,
        int $legId,
        DateTimeImmutable $endDate,
        int $actorUserId,
        string $reason,
    ): bool {
        if ($companyId <= 0 || $branchId <= 0 || $tripId <= 0 || $legId <= 0) {
            throw new RuntimeException('No se puede actualizar la fecha de fin de un tramo sin identificar empresa, sucursal, viaje y tramo.');
        }

        $before = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->get()->getRowArray();
        if ($before === null) {
            throw new RuntimeException('No se pudo actualizar la fecha de fin del tramo.');
        }
        $current = trim((string) ($before['fecha_fin'] ?? ''));
        if ($current !== '' && ! str_starts_with($current, '0000-00-00')) {
            return false;
        }

        $now = date('Y-m-d H:i:s');
        $changes = [
            'fecha_fin' => $endDate->format('Y-m-d'),
            'updated_at' => $now,
            'updated_by' => $actorUserId,
        ];

        $updated = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->groupStart()
            ->where('fecha_fin', null)
            ->orWhere('fecha_fin <', '1000-01-01')
            ->groupEnd()
            ->update($changes);
        if (! $updated || $this->database->affectedRows() <= 0) {
            return false;
        }

        $after = array_merge($before, $changes);
        $after['motivo_correccion'] = $reason;
        $this->audit($companyId, $branchId, $tripId, $legId, 'CORRECCION', $before, $after, $actorUserId, $now);

        return true;
    }

    public function lastLegEndDate(int $companyId, int $tripId): ?DateTimeImmutable
    {
        $row = $this->database->table('viaje_operativo_tramos')
            ->select('fecha_fin')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('anulado_at', null)
            ->orderBy('orden', 'DESC')
            ->get()->getResultArray();
        if ($row === []) {
            return null;
        }

        $raw = trim((string) ($row[0]['fecha_fin'] ?? ''));
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return null;
        }

        return new DateTimeImmutable(substr($raw, 0, 10));
    }

    /** @return array<string,mixed> */
    private function payload(TripLeg $leg): array
    {
        $liquidation = $leg->liquidation();
        $basis = $leg->liquidationBasis();

        return [
            'cliente_id' => $leg->customerId(),
            'codigo_origen_destino' => $leg->originDestinationCode(),
            'localidad_origen_id' => $leg->originLocalityId(),
            'localidad_destino_id' => $leg->destinationLocalityId(),
            'origen' => $leg->origin(),
            'destino' => $leg->destination(),
            'km' => $leg->kilometers() === null ? null : $this->decimal($leg->kilometers(), 2),
            'toneladas' => $leg->tonnes() === null ? null : $this->decimal($leg->tonnes(), 2),
            ...$this->invoicePayload($leg->invoice()),
            'moneda_liquidacion' => $liquidation->currency(),
            'cotizacion_liquidacion' => $this->decimal($liquidation->exchangeRate(), 6),
            'flete_liquidacion' => $liquidation->amount() === null ? null : $this->decimal($liquidation->amount(), 4),
            'flete_liquidacion_ars' => $liquidation->amountArs() === null ? null : $this->decimal($liquidation->amountArs(), 4),
            'modo_liquidacion' => $basis->mode(),
            'toneladas_liquidacion' => $basis->tonnes() === null ? null : $this->decimal($basis->tonnes(), 3),
            'precio_unitario_liquidacion' => $basis->unitPrice() === null ? null : $this->decimal($basis->unitPrice(), 4),
            'fecha_inicio' => $leg->startDate()?->format('Y-m-d'),
            'fecha_fin' => $leg->endDate()?->format('Y-m-d'),
            'observaciones' => $leg->notes(),
        ];
    }

    /** @return array<string,?string> */
    private function invoicePayload(TripLegAmount $invoice): array
    {
        return [
            'moneda' => $invoice->currency(),
            'cotizacion' => $this->decimal($invoice->exchangeRate(), 6),
            'flete_facturacion' => $invoice->amount() === null ? null : $this->decimal($invoice->amount(), 4),
            'flete_facturacion_ars' => $invoice->amountArs() === null ? null : $this->decimal($invoice->amountArs(), 4),
        ];
    }

    private function decimal(float $value, int $scale): string
    {
        return number_format($value, $scale, '.', '');
    }
}
