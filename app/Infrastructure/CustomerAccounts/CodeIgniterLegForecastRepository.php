<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use App\Application\CustomerAccounts\Port\LegForecastRepository;
use App\Domain\CustomerAccounts\LegForecast;
use App\Domain\CustomerAccounts\Money;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use RuntimeException;

/**
 * Deuda prevista por tramo (#589). Las versiones no se editan: cada cambio
 * cierra la vigente y agrega otra. `clave_vigente` es única por empresa, así
 * dos guardados simultáneos del mismo tramo no dejan dos previstos vigentes.
 */
final class CodeIgniterLegForecastRepository implements LegForecastRepository
{
    private const FORECASTS = 'cliente_cc_previstos';
    private const EXCEPTIONS = 'cliente_cc_previstos_excepciones';

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function findActiveForUpdate(int $companyId, int $legId): ?array
    {
        $sql = 'SELECT id, tramo_id, viaje_id, sucursal_id, cliente_id, moneda, importe_original, cotizacion, importe_ars FROM '
            . $this->database->prefixTable(self::FORECASTS)
            . ' WHERE empresa_id = ? AND clave_vigente = ?';
        if ($this->database->DBDriver !== 'SQLite3') {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->database->query($sql, [$companyId, LegForecast::keyFor($legId)])->getRowArray();
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'forecast' => LegForecast::restore(
                (int) $row['tramo_id'],
                (int) $row['viaje_id'],
                (int) $row['sucursal_id'],
                (int) $row['cliente_id'],
                (string) $row['moneda'],
                Money::toMinor((string) $row['importe_original']),
                $row['cotizacion'] === null ? null : Money::toMinor((string) $row['cotizacion'], Money::RATE_SCALE),
                $row['importe_ars'] === null ? null : Money::toMinor((string) $row['importe_ars']),
            ),
        ];
    }

    public function add(int $companyId, LegForecast $forecast, ?int $replacesId, int $userId, DateTimeImmutable $now): int
    {
        $this->database->table(self::FORECASTS)->insert([
            'empresa_id' => $companyId,
            'cliente_id' => $forecast->customerId(),
            'sucursal_id' => $forecast->branchId(),
            'viaje_id' => $forecast->tripId(),
            'tramo_id' => $forecast->legId(),
            'moneda' => $forecast->currency(),
            'importe_original' => Money::format($forecast->amountMinor()),
            'cotizacion' => $forecast->rateMicros() === null ? null : Money::format($forecast->rateMicros(), Money::RATE_SCALE),
            'importe_ars' => $forecast->arsMinor() === null ? null : Money::format($forecast->arsMinor()),
            'estado' => self::VIGENTE,
            'clave_vigente' => $forecast->activeKey(),
            'reemplaza_id' => $replacesId,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'created_by' => $userId,
        ]);
        $id = (int) $this->database->insertID();
        if ($id <= 0) {
            throw new RuntimeException('No se pudo registrar la deuda prevista del tramo.');
        }

        return $id;
    }

    public function close(int $companyId, int $forecastId, string $status, string $reason, ?int $chargeId, int $userId, DateTimeImmutable $now): void
    {
        $this->database->table(self::FORECASTS)
            ->where('empresa_id', $companyId)
            ->where('id', $forecastId)
            ->where('estado', self::VIGENTE)
            ->update([
                'estado' => $status,
                'clave_vigente' => null,
                'cargo_id' => $chargeId,
                'motivo_cierre' => mb_substr($reason, 0, 30),
                'cerrado_at' => $now->format('Y-m-d H:i:s'),
                'cerrado_por' => $userId,
            ]);
        if ($this->database->affectedRows() !== 1) {
            throw new RuntimeException('La deuda prevista del tramo cambió mientras se guardaba. Volvé a intentarlo.');
        }
    }

    public function legIdsOfTrip(int $companyId, int $tripId): array
    {
        $rows = $this->database->table('viaje_operativo_tramos')
            ->select('id')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->orderBy('id')
            ->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function tripBranchForUpdate(int $companyId, ?array $branchIds, int $tripId): ?int
    {
        $sql = 'SELECT sucursal_id FROM ' . $this->database->prefixTable('viajes_operativos') . ' WHERE empresa_id = ? AND id = ?';
        $binds = [$companyId, $tripId];
        if ($branchIds !== null) {
            $sql .= ' AND sucursal_id IN (' . implode(',', array_fill(0, count($branchIds), '?')) . ')';
            $binds = [...$binds, ...$branchIds];
        }
        if ($this->database->DBDriver !== 'SQLite3') {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->database->query($sql, $binds)->getRowArray();

        return $row === null ? null : (int) $row['sucursal_id'];
    }

    public function hasActiveException(int $companyId, int $tripId): bool
    {
        return $this->database->table(self::EXCEPTIONS)
            ->where('empresa_id', $companyId)
            ->where('clave_vigente', 'VIAJE:' . $tripId)
            ->countAllResults() > 0;
    }

    public function addException(int $companyId, int $branchId, int $tripId, string $reason, int $userId, DateTimeImmutable $now): int
    {
        $this->database->table(self::EXCEPTIONS)->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'viaje_id' => $tripId,
            'motivo' => $reason,
            'estado' => self::VIGENTE,
            'clave_vigente' => 'VIAJE:' . $tripId,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'created_by' => $userId,
        ]);
        $id = (int) $this->database->insertID();
        if ($id <= 0) {
            throw new RuntimeException('No se pudo registrar la excepción del viaje.');
        }

        return $id;
    }

    public function liftException(int $companyId, int $tripId, string $reason, int $userId, DateTimeImmutable $now): bool
    {
        $this->database->table(self::EXCEPTIONS)
            ->where('empresa_id', $companyId)
            ->where('clave_vigente', 'VIAJE:' . $tripId)
            ->update([
                'estado' => 'LEVANTADA',
                'clave_vigente' => null,
                'motivo_levantamiento' => $reason,
                'levantado_at' => $now->format('Y-m-d H:i:s'),
                'levantado_por' => $userId,
            ]);

        return $this->database->affectedRows() === 1;
    }
}
