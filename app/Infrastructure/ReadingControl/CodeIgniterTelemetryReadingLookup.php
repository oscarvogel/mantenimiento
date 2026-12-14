<?php

declare(strict_types=1);

namespace App\Infrastructure\ReadingControl;

use App\Application\ReadingControl\Port\TelemetryReadingLookup;
use App\Application\ReadingControl\TelemetryReadingSnapshot;
use App\Application\ReadingControl\TelemetryReadingTarget;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;

/**
 * Lee la última instantánea de telemetría desde la proyección de estado
 * actual, con aislamiento por empresa.
 *
 * Prefiere el vínculo PRINCIPAL y, entre iguales, la observación más reciente.
 * No toma el dato desde el navegador: el servidor siempre resuelve la fuente.
 */
final class CodeIgniterTelemetryReadingLookup implements TelemetryReadingLookup
{
    public function __construct(
        private readonly BaseConnection $database,
    ) {
    }

    public function snapshotsFor(int $companyId, array $equipmentIds): array
    {
        $equipmentIds = array_values(array_unique(array_filter(array_map('intval', $equipmentIds), static fn (int $id): bool => $id > 0)));
        if ($companyId <= 0 || $equipmentIds === [] || ! $this->hasTelemetryTables()) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($equipmentIds), '?'));
        $rows = $this->database->query(
            'SELECT t.id, t.equipo_id, t.integracion_id, t.unidad_externa, '
            . "COALESCE(NULLIF(i.proveedor, ''), t.proveedor) AS proveedor, "
            . 't.kilometraje, t.observada_en, t.ausente, et.rol '
            . 'FROM telematia_ultima_lectura t '
            . 'INNER JOIN integraciones_telemetria i '
            . '  ON i.id = t.integracion_id AND i.empresa_id = t.empresa_id AND i.activo = 1 '
            . 'INNER JOIN equipo_telemetria et '
            . '  ON et.integracion_id = t.integracion_id AND et.unidad_externa = t.unidad_externa '
            . ' AND et.equipo_id = t.equipo_id AND et.empresa_id = t.empresa_id AND et.activo = 1 '
            . 'WHERE t.empresa_id = ? AND t.equipo_id IN (' . $placeholders . ') '
            . 'ORDER BY t.equipo_id ASC, t.observada_en DESC, t.id DESC',
            array_merge([$companyId], $equipmentIds),
        )->getResultArray();

        $best = [];
        foreach ($rows as $row) {
            $equipmentId = (int) $row['equipo_id'];
            $candidate = $this->snapshotFromRow($row);
            $isPrincipal = strtoupper(trim((string) ($row['rol'] ?? ''))) === 'PRINCIPAL';

            if (! isset($best[$equipmentId])) {
                $best[$equipmentId] = ['snapshot' => $candidate, 'principal' => $isPrincipal];
                continue;
            }

            $current = $best[$equipmentId];
            if ($this->isPreferred($candidate, $isPrincipal, $current['snapshot'], $current['principal'])) {
                $best[$equipmentId] = ['snapshot' => $candidate, 'principal' => $isPrincipal];
            }
        }

        $result = [];
        foreach ($best as $equipmentId => $entry) {
            $result[$equipmentId] = $entry['snapshot'];
        }

        return $result;
    }

    public function target(int $companyId, int $equipmentId): ?TelemetryReadingTarget
    {
        if ($companyId <= 0 || $equipmentId <= 0) {
            return null;
        }

        $row = $this->database->query(
            'SELECT e.id, e.sucursal_id, e.codigo, e.km_actual, lr.fecha_lectura AS ultima_fecha '
            . 'FROM equipos e '
            . 'INNER JOIN tipos_equipo te ON te.id = e.tipo_equipo_id AND te.activo = 1 AND te.controla_km = 1 '
            . 'INNER JOIN sucursales s ON s.id = e.sucursal_id AND s.empresa_id = e.empresa_id '
            . '  AND s.estado = 1 AND s.deleted_at IS NULL '
            . 'LEFT JOIN ( '
            . '  SELECT le.equipo_id, le.fecha_lectura FROM lecturas_equipo le '
            . '  WHERE le.empresa_id = ? AND le.anulada = 0 '
            . '    AND le.id = ( '
            . '      SELECT l2.id FROM lecturas_equipo l2 '
            . '      WHERE l2.empresa_id = le.empresa_id AND l2.equipo_id = le.equipo_id AND l2.anulada = 0 '
            . '      ORDER BY l2.fecha_lectura DESC, l2.id DESC LIMIT 1 '
            . '    ) '
            . ') lr ON lr.equipo_id = e.id '
            . "WHERE e.id = ? AND e.empresa_id = ? AND e.estado = 'ACTIVO' AND e.deleted_at IS NULL",
            [$companyId, $equipmentId, $companyId],
        )->getRowArray();

        if ($row === null) {
            return null;
        }

        $snapshots = $this->snapshotsFor($companyId, [$equipmentId]);

        return new TelemetryReadingTarget(
            equipmentId: (int) $row['id'],
            branchId: (int) $row['sucursal_id'],
            equipmentCode: (string) $row['codigo'],
            currentKm: $row['km_actual'] === null ? null : (int) $row['km_actual'],
            lastReadingAt: $this->date($row['ultima_fecha'] ?? null),
            snapshot: $snapshots[$equipmentId] ?? null,
        );
    }

    /** @param array<string,mixed> $row */
    private function snapshotFromRow(array $row): TelemetryReadingSnapshot
    {
        return new TelemetryReadingSnapshot(
            equipmentId: (int) $row['equipo_id'],
            integrationId: (int) $row['integracion_id'],
            kilometers: $row['kilometraje'] === null ? null : (int) $row['kilometraje'],
            observedAt: $this->date($row['observada_en'] ?? null),
            provider: isset($row['proveedor']) && trim((string) $row['proveedor']) !== ''
                ? trim((string) $row['proveedor'])
                : null,
            externalUnitId: isset($row['unidad_externa']) && trim((string) $row['unidad_externa']) !== ''
                ? trim((string) $row['unidad_externa'])
                : null,
            absent: (int) ($row['ausente'] ?? 0) === 1,
        );
    }

    private function isPreferred(
        TelemetryReadingSnapshot $candidate,
        bool $candidatePrincipal,
        TelemetryReadingSnapshot $current,
        bool $currentPrincipal,
    ): bool {
        if ($candidatePrincipal !== $currentPrincipal) {
            return $candidatePrincipal;
        }

        $candidateDate = $candidate->observedAt?->getTimestamp() ?? PHP_INT_MIN;
        $currentDate = $current->observedAt?->getTimestamp() ?? PHP_INT_MIN;
        if ($candidateDate !== $currentDate) {
            return $candidateDate > $currentDate;
        }

        return $candidate->integrationId < $current->integrationId;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasTelemetryTables(): bool
    {
        return $this->database->tableExists('telematia_ultima_lectura')
            && $this->database->tableExists('integraciones_telemetria')
            && $this->database->tableExists('equipo_telemetria');
    }
}
