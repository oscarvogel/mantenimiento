<?php

declare(strict_types=1);

namespace App\Infrastructure\Assets;

use App\Application\Assets\Port\EquipmentAssemblyCatalog;
use App\Application\Assets\Port\EquipmentFleetCatalog;
use App\Application\Assets\Port\EquipmentFleetLookup;
use App\Domain\Assets\Equipment;
use App\Domain\Assets\EquipmentRelation;
use CodeIgniter\Database\BaseConnection;

final class CodeIgniterEquipmentFleetLookup implements EquipmentFleetLookup, EquipmentFleetCatalog, EquipmentAssemblyCatalog
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function activeEquipment(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $query = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente')
            ->where('e.empresa_id', $companyId)
            ->where('e.estado', Equipment::ACTIVE)
            ->where('e.deleted_at', null)
            ->orderBy('e.patente', 'ASC')
            ->orderBy('e.codigo', 'ASC');
        if ($branchIds !== null) {
            $query->whereIn('e.sucursal_id', $branchIds);
        }

        return array_map(fn (array $row): array => $this->catalogItem($row), $query->get()->getResultArray());
    }

    public function activeEquipmentById(int $companyId, int $equipmentId): ?array
    {
        $row = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente')
            ->where('e.empresa_id', $companyId)
            ->where('e.id', $equipmentId)
            ->where('e.estado', Equipment::ACTIVE)
            ->where('e.deleted_at', null)
            ->get()->getRowArray();

        return $row === null ? null : $this->catalogItem($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, branchId: int, label: string, plate: string, code: string}
     */
    private function catalogItem(array $row): array
    {
        $plate = trim((string) ($row['patente'] ?? ''));
        $code = trim((string) ($row['codigo'] ?? ''));

        return [
            'id' => (int) $row['id'],
            'branchId' => (int) $row['sucursal_id'],
            'label' => $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code,
            'plate' => $plate,
            'code' => $code,
        ];
    }

    public function equipment(int $companyId, int $equipmentId): ?array
    {
        $row = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente, e.estado, t.nombre AS tipo_nombre')
            ->join('tipos_equipo t', 't.id = e.tipo_equipo_id')
            ->where('e.empresa_id', $companyId)
            ->where('e.id', $equipmentId)
            ->where('e.deleted_at', null)
            ->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        return $this->toFleetItem($row);
    }

    public function equipmentByPlate(int $companyId, string $plate): ?array
    {
        $plate = trim($plate);
        if ($plate === '') {
            return null;
        }

        $row = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente, e.estado, t.nombre AS tipo_nombre')
            ->join('tipos_equipo t', 't.id = e.tipo_equipo_id')
            ->where('e.empresa_id', $companyId)
            ->where('e.patente', $plate)
            ->where('e.deleted_at', null)
            ->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        return $this->toFleetItem($row);
    }

    /**
     * @param list<int> $equipmentIds
     *
     * @return array<int, list<array{id:int,label:string,plate:string,code:string}>>
     */
    public function activeTrailers(int $companyId, array $equipmentIds): array
    {
        if ($equipmentIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($equipmentIds), '?'));
        $rows = $this->database->query(
            'SELECT r.equipo_principal_id, r.equipo_relacionado_id, '
            . 'ep.codigo AS principal_codigo, ep.patente AS principal_patente, tp.nombre AS principal_tipo, '
            . 'er.codigo AS related_codigo, er.patente AS related_patente, tr.nombre AS related_tipo '
            . 'FROM equipo_relaciones r '
            . 'INNER JOIN equipos ep ON ep.id = r.equipo_principal_id AND ep.empresa_id = r.empresa_id '
            . 'AND ep.estado = ? AND ep.deleted_at IS NULL '
            . 'INNER JOIN tipos_equipo tp ON tp.id = ep.tipo_equipo_id '
            . 'INNER JOIN equipos er ON er.id = r.equipo_relacionado_id AND er.empresa_id = r.empresa_id '
            . 'AND er.estado = ? AND er.deleted_at IS NULL '
            . 'INNER JOIN tipos_equipo tr ON tr.id = er.tipo_equipo_id '
            . 'WHERE r.empresa_id = ? AND r.tipo_relacion = ? AND r.hasta IS NULL '
            . 'AND (r.equipo_principal_id IN (' . $placeholders . ') OR r.equipo_relacionado_id IN (' . $placeholders . ')) '
            . 'ORDER BY er.patente ASC, er.codigo ASC',
            array_merge(
                [Equipment::ACTIVE, Equipment::ACTIVE, $companyId, EquipmentRelation::TRACTOR_TRAILER],
                $equipmentIds,
                $equipmentIds
            ),
        )->getResultArray();

        $requested = array_fill_keys(array_map('intval', $equipmentIds), true);
        $trailers = [];
        foreach ($rows as $row) {
            $principalId = (int) $row['equipo_principal_id'];
            $relatedId = (int) $row['equipo_relacionado_id'];

            if (isset($requested[$principalId])) {
                $this->appendTrailer(
                    $trailers,
                    $principalId,
                    (int) $row['equipo_relacionado_id'],
                    (string) $row['related_codigo'],
                    (string) $row['related_patente'],
                    (string) $row['related_tipo']
                );
            }
            if (isset($requested[$relatedId])) {
                $this->appendTrailer(
                    $trailers,
                    $relatedId,
                    (int) $row['equipo_principal_id'],
                    (string) $row['principal_codigo'],
                    (string) $row['principal_patente'],
                    (string) $row['principal_tipo']
                );
            }
        }

        return $trailers;
    }

    /**
     * @param array<int, list<array{id:int,label:string,plate:string,code:string}>> $trailers
     */
    private function appendTrailer(
        array &$trailers,
        int $equipmentId,
        int $trailerId,
        string $code,
        string $plate,
        string $typeName
    ): void {
        if (! $this->isTrailer($typeName)) {
            return;
        }

        $code = trim($code);
        $plate = trim($plate);
        $trailers[$equipmentId][] = [
            'id' => $trailerId,
            'label' => $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code,
            'plate' => $plate,
            'code' => $code,
        ];
    }

    public function activeTractors(int $companyId, ?array $branchIds): array
    {
        if ($branchIds === []) {
            return [];
        }
        $query = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente, e.km_actual, t.nombre AS tipo_nombre, t.controla_km')
            ->join('tipos_equipo t', 't.id = e.tipo_equipo_id')
            ->where('e.empresa_id', $companyId)
            ->where('e.estado', Equipment::ACTIVE)
            ->where('e.deleted_at', null)
            ->orderBy('e.patente', 'ASC')
            ->orderBy('e.codigo', 'ASC');
        if ($branchIds !== null) {
            $query->whereIn('e.sucursal_id', $branchIds);
        }

        $tractors = [];
        foreach ($query->get()->getResultArray() as $row) {
            if (! $this->isTractor((string) $row['tipo_nombre'])) {
                continue;
            }
            $tractors[] = $this->assemblyItemFromRow($row);
        }

        return $tractors;
    }

    public function activeTrailersByTractor(int $companyId, array $tractorIds, ?array $branchIds): array
    {
        if ($tractorIds === [] || $branchIds === []) {
            return [];
        }
        $tractorIds = array_values(array_map('intval', $tractorIds));
        $placeholders = implode(', ', array_fill(0, count($tractorIds), '?'));
        $sql = 'SELECT r.equipo_principal_id, r.equipo_relacionado_id, '
            . 'ep.sucursal_id AS principal_branch, ep.codigo AS principal_codigo, ep.patente AS principal_patente, '
            . 'ep.km_actual AS principal_km, tp.nombre AS principal_tipo, tp.controla_km AS principal_controls_km, '
            . 'er.sucursal_id AS related_branch, er.codigo AS related_codigo, er.patente AS related_patente, '
            . 'er.km_actual AS related_km, tr.nombre AS related_tipo, tr.controla_km AS related_controls_km '
            . 'FROM equipo_relaciones r '
            . 'INNER JOIN equipos ep ON ep.id = r.equipo_principal_id AND ep.empresa_id = r.empresa_id '
            . 'AND ep.estado = ? AND ep.deleted_at IS NULL '
            . 'INNER JOIN tipos_equipo tp ON tp.id = ep.tipo_equipo_id '
            . 'INNER JOIN equipos er ON er.id = r.equipo_relacionado_id AND er.empresa_id = r.empresa_id '
            . 'AND er.estado = ? AND er.deleted_at IS NULL '
            . 'INNER JOIN tipos_equipo tr ON tr.id = er.tipo_equipo_id '
            . 'WHERE r.empresa_id = ? AND r.tipo_relacion = ? AND r.hasta IS NULL '
            . 'AND (r.equipo_principal_id IN (' . $placeholders . ') OR r.equipo_relacionado_id IN (' . $placeholders . ')) ';
        $binds = array_merge(
            [Equipment::ACTIVE, Equipment::ACTIVE, $companyId, EquipmentRelation::TRACTOR_TRAILER],
            $tractorIds,
            $tractorIds,
        );
        if ($branchIds !== null) {
            $branchPlaceholders = implode(', ', array_fill(0, count($branchIds), '?'));
            $sql .= 'AND ep.sucursal_id IN (' . $branchPlaceholders . ') '
                . 'AND er.sucursal_id IN (' . $branchPlaceholders . ') ';
            $binds = array_merge($binds, $branchIds, $branchIds);
        }
        $sql .= 'ORDER BY er.patente ASC, er.codigo ASC';

        $requested = array_fill_keys($tractorIds, true);
        $trailers = [];
        foreach ($this->database->query($sql, $binds)->getResultArray() as $row) {
            $principalId = (int) $row['equipo_principal_id'];
            $relatedId = (int) $row['equipo_relacionado_id'];

            if (isset($requested[$principalId]) && $this->isTrailer((string) $row['related_tipo'])) {
                $this->appendAssemblyTrailer($trailers, $principalId, $relatedId, [
                    'id' => $relatedId,
                    'branchId' => (int) $row['related_branch'],
                    'code' => (string) $row['related_codigo'],
                    'plate' => (string) $row['related_patente'],
                    'kmActual' => $row['related_km'] === null ? null : (int) $row['related_km'],
                    'controlsKm' => (int) ($row['related_controls_km'] ?? 0) !== 0,
                ]);
            }
            if (isset($requested[$relatedId]) && $this->isTrailer((string) $row['principal_tipo'])) {
                $this->appendAssemblyTrailer($trailers, $relatedId, $principalId, [
                    'id' => $principalId,
                    'branchId' => (int) $row['principal_branch'],
                    'code' => (string) $row['principal_codigo'],
                    'plate' => (string) $row['principal_patente'],
                    'kmActual' => $row['principal_km'] === null ? null : (int) $row['principal_km'],
                    'controlsKm' => (int) ($row['principal_controls_km'] ?? 0) !== 0,
                ]);
            }
        }
        // El orden de la consulta depende de qué lado guardó la relación; se
        // ordena por patente y código del semirremolque ya resuelto.
        foreach ($trailers as &$items) {
            usort($items, static fn (array $left, array $right): int => [
                $left['plate'], $left['code'], $left['id'],
            ] <=> [
                $right['plate'], $right['code'], $right['id'],
            ]);
        }
        unset($items);

        return $trailers;
    }

    public function assemblyEquipmentById(int $companyId, int $equipmentId, ?array $branchIds): ?array
    {
        if ($branchIds === [] || $equipmentId <= 0) {
            return null;
        }
        $query = $this->database->table('equipos e')
            ->select('e.id, e.sucursal_id, e.codigo, e.patente, e.km_actual, t.nombre AS tipo_nombre, t.controla_km')
            ->join('tipos_equipo t', 't.id = e.tipo_equipo_id')
            ->where('e.empresa_id', $companyId)
            ->where('e.id', $equipmentId)
            ->where('e.estado', Equipment::ACTIVE)
            ->where('e.deleted_at', null);
        if ($branchIds !== null) {
            $query->whereIn('e.sucursal_id', $branchIds);
        }
        $row = $query->get()->getRowArray();
        if ($row === null) {
            return null;
        }

        $typeName = (string) $row['tipo_nombre'];

        return $this->assemblyItemFromRow($row) + [
            'tractor' => $this->isTractor($typeName),
            'trailer' => $this->isTrailer($typeName),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}
     */
    private function assemblyItemFromRow(array $row): array
    {
        $plate = trim((string) ($row['patente'] ?? ''));
        $code = trim((string) ($row['codigo'] ?? ''));

        return [
            'id' => (int) $row['id'],
            'branchId' => (int) $row['sucursal_id'],
            'label' => $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code,
            'plate' => $plate,
            'code' => $code,
            'kmActual' => ($row['km_actual'] ?? null) === null ? null : (int) $row['km_actual'],
            'controlsKm' => (int) ($row['controla_km'] ?? 0) !== 0,
        ];
    }

    /**
     * @param array<int, list<array{id: int, branchId: int, label: string, plate: string, code: string, kmActual: int|null, controlsKm: bool}>> $trailers
     * @param array{id: int, branchId: int, code: string, plate: string, kmActual: int|null, controlsKm: bool} $trailer
     */
    private function appendAssemblyTrailer(array &$trailers, int $tractorId, int $trailerId, array $trailer): void
    {
        foreach ($trailers[$tractorId] ?? [] as $existing) {
            if ($existing['id'] === $trailerId) {
                return;
            }
        }
        $plate = trim($trailer['plate']);
        $code = trim($trailer['code']);
        $trailers[$tractorId][] = [
            'id' => $trailer['id'],
            'branchId' => $trailer['branchId'],
            'label' => $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code,
            'plate' => $plate,
            'code' => $code,
            'kmActual' => $trailer['kmActual'],
            'controlsKm' => $trailer['controlsKm'],
        ];
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,branchId:int,label:string,plate:string,code:string,tractor:bool,trailer:bool}
     */
    private function toFleetItem(array $row): array
    {
        $plate = trim((string) ($row['patente'] ?? ''));
        $code = trim((string) ($row['codigo'] ?? ''));

        return [
            'id' => (int) $row['id'],
            'branchId' => (int) $row['sucursal_id'],
            'label' => $plate !== '' ? $plate . ($code !== '' ? ' · ' . $code : '') : $code,
            'plate' => $plate,
            'code' => $code,
            'tractor' => $this->isTractor((string) ($row['tipo_nombre'] ?? '')),
            'trailer' => $this->isTrailer((string) ($row['tipo_nombre'] ?? '')),
        ];
    }

    /**
     * El rol fisico de la unidad se deduce del nombre del tipo de equipo.
     *
     * Es una regla de negocio que hoy vive sobre texto libre: renombrar un
     * tipo, por ejemplo "Semirremolque" a "Remolque sider", la cambia en
     * silencio. La forma definitiva es un atributo explicito en `tipos_equipo`,
     * con su carga de datos y su pantalla de catalogo. Mientras tanto, el
     * criterio vive en el contexto que es dueno del catalogo.
     */
    private function isTrailer(string $tipo): bool
    {
        return preg_match('/acoplado|semirremolque|remolque|batea/', $this->normalize($tipo)) === 1;
    }

    private function isTractor(string $tipo): bool
    {
        return preg_match('/camion|tractor|chasis|cabina|utilitario|pickup/', $this->normalize($tipo)) === 1;
    }

    private function normalize(string $tipo): string
    {
        return strtr(mb_strtolower($tipo), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u',
        ]);
    }
}
