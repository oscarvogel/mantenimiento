<?php

declare(strict_types=1);

namespace App\Infrastructure\Trips;

use App\Application\Trips\Port\TripLegCommercialLookup;
use App\Domain\Trips\TripLegCommercialData;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Adaptador sobre `viaje_operativo_tramos`: toda lectura lleva empresa_id y
 * viaje_id para que un tramo de otro viaje o empresa nunca aparezca.
 */
final class CodeIgniterTripLegCommercialLookup implements TripLegCommercialLookup
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function find(int $companyId, int $tripId, int $legId): ?TripLegCommercialData
    {
        if ($companyId <= 0 || $tripId <= 0 || $legId <= 0) {
            return null;
        }

        $row = $this->database->table('viaje_operativo_tramos')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('id', $legId)
            ->where('anulado_at', null)
            ->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        return new TripLegCommercialData(
            self::nullableInt($row['cliente_id'] ?? null),
            (string) ($row['origen'] ?? ''),
            (string) ($row['destino'] ?? ''),
            self::nullableInt($row['localidad_origen_id'] ?? null),
            self::nullableInt($row['localidad_destino_id'] ?? null),
            self::date($row['fecha_inicio'] ?? null),
            self::date($row['fecha_fin'] ?? null),
            (string) ($row['moneda'] ?? 'ARS'),
            (float) ($row['cotizacion'] ?? 1.0),
            self::nullableAmount($row['flete_facturacion'] ?? null),
        );
    }

    public function activeLegIds(int $companyId, int $tripId): array
    {
        if ($companyId <= 0 || $tripId <= 0) {
            return [];
        }

        $rows = $this->database->table('viaje_operativo_tramos')
            ->select('id')
            ->where('empresa_id', $companyId)
            ->where('viaje_id', $tripId)
            ->where('anulado_at', null)
            ->orderBy('orden', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return (int) $value;
    }

    private static function nullableAmount(mixed $value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return (float) $value;
    }

    private static function date(mixed $value): ?DateTimeImmutable
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return null;
        }

        return new DateTimeImmutable(substr($raw, 0, 10));
    }
}
