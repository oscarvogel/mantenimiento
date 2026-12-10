<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\WorkOrders\Port\CostConceptCatalog;
use CodeIgniter\Database\BaseConnection;
use DomainException;

/**
 * Persistencia del catálogo de conceptos de costo y de sus plantillas.
 *
 * Todo acceso se scopea por empresa. Los conceptos se inactivan, nunca se borran: el
 * snapshot de `orden_costos` conserva el nombre y el importe aplicado aunque el concepto
 * cambie o deje de estar disponible.
 */
final class CodeIgniterCostConceptCatalog implements CostConceptCatalog
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function list(int $companyId, bool $onlyActive = true): array
    {
        $builder = $this->database->table('costos_conceptos')
            ->select('id, nombre, categoria, unidad, importe_unitario, permite_editar_importe, activo')
            ->where('empresa_id', $companyId);

        if ($onlyActive) {
            $builder->where('activo', 1);
        }

        return array_map(
            fn (array $row): array => $this->hydrate($row),
            $builder->orderBy('categoria', 'ASC')->orderBy('nombre', 'ASC')->get()->getResultArray(),
        );
    }

    public function find(int $companyId, int $conceptId): ?array
    {
        $row = $this->database->table('costos_conceptos')
            ->select('id, nombre, categoria, unidad, importe_unitario, permite_editar_importe, activo')
            ->where('empresa_id', $companyId)
            ->where('id', $conceptId)
            ->get()->getRowArray();

        return $row === null ? null : $this->hydrate($row);
    }

    public function findMany(int $companyId, array $conceptIds): array
    {
        if ($conceptIds === []) {
            return [];
        }

        $rows = $this->database->table('costos_conceptos')
            ->select('id, nombre, categoria, unidad, importe_unitario, permite_editar_importe, activo')
            ->where('empresa_id', $companyId)
            ->whereIn('id', $conceptIds)
            ->get()->getResultArray();

        $concepts = [];
        foreach ($rows as $row) {
            $concept = $this->hydrate($row);
            $concepts[$concept['id']] = $concept;
        }

        return $concepts;
    }

    public function create(int $companyId, int $actorUserId, array $data): int
    {
        $this->assertUniqueName($companyId, (string) $data['nombre'], null);
        $now = date('Y-m-d H:i:s');

        $this->database->table('costos_conceptos')->insert([
            'empresa_id' => $companyId,
            'nombre' => $data['nombre'],
            'categoria' => $data['categoria'],
            'unidad' => $data['unidad'],
            'importe_unitario' => $data['importe_unitario'],
            'permite_editar_importe' => $data['permite_editar_importe'] ? 1 : 0,
            'activo' => 1,
            'created_at' => $now,
            'updated_at' => $now,
            'created_by' => $actorUserId,
            'updated_by' => $actorUserId,
        ]);

        $id = (int) $this->database->insertID();
        if ($id <= 0) {
            throw new DomainException('No se pudo crear el concepto de costo.');
        }

        return $id;
    }

    public function update(int $companyId, int $conceptId, int $actorUserId, array $data): void
    {
        if ($this->find($companyId, $conceptId) === null) {
            throw new DomainException('El concepto de costo indicado no existe en la empresa.');
        }
        $this->assertUniqueName($companyId, (string) $data['nombre'], $conceptId);

        $this->database->table('costos_conceptos')
            ->where('empresa_id', $companyId)
            ->where('id', $conceptId)
            ->update([
                'nombre' => $data['nombre'],
                'categoria' => $data['categoria'],
                'unidad' => $data['unidad'],
                'importe_unitario' => $data['importe_unitario'],
                'permite_editar_importe' => $data['permite_editar_importe'] ? 1 : 0,
                'updated_at' => date('Y-m-d H:i:s'),
                'updated_by' => $actorUserId,
            ]);
    }

    public function setActive(int $companyId, int $conceptId, int $actorUserId, bool $active): void
    {
        if ($this->find($companyId, $conceptId) === null) {
            throw new DomainException('El concepto de costo indicado no existe en la empresa.');
        }

        $this->database->table('costos_conceptos')
            ->where('empresa_id', $companyId)
            ->where('id', $conceptId)
            ->update([
                'activo' => $active ? 1 : 0,
                'updated_at' => date('Y-m-d H:i:s'),
                'updated_by' => $actorUserId,
            ]);
    }

    public function template(int $companyId, int $serviceTypeId): array
    {
        $rows = $this->database->table('tipo_servicio_costos_conceptos t')
            ->select('t.concepto_id, t.cantidad, c.nombre, c.categoria, c.unidad, c.importe_unitario, c.permite_editar_importe, c.activo')
            ->join('costos_conceptos c', 'c.id = t.concepto_id AND c.empresa_id = t.empresa_id', 'inner')
            ->where('t.empresa_id', $companyId)
            ->where('t.tipo_servicio_id', $serviceTypeId)
            ->orderBy('t.orden', 'ASC')
            ->orderBy('c.nombre', 'ASC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'concepto_id' => (int) $row['concepto_id'],
            'nombre' => (string) $row['nombre'],
            'categoria' => (string) $row['categoria'],
            'unidad' => (string) $row['unidad'],
            'importe_unitario' => (string) $row['importe_unitario'],
            'cantidad' => (string) $row['cantidad'],
            'permite_editar_importe' => (bool) $row['permite_editar_importe'],
            'activo' => (bool) $row['activo'],
        ], $rows);
    }

    public function replaceTemplate(int $companyId, int $serviceTypeId, array $lines): void
    {
        $service = $this->database->table('tipos_servicio')
            ->select('id, empresa_id')
            ->where('id', $serviceTypeId)
            ->get()->getRowArray();
        if ($service === null || ($service['empresa_id'] !== null && (int) $service['empresa_id'] !== $companyId)) {
            throw new DomainException('El tipo de servicio indicado no existe en la empresa.');
        }

        $this->database->table('tipo_servicio_costos_conceptos')
            ->where('empresa_id', $companyId)
            ->where('tipo_servicio_id', $serviceTypeId)
            ->delete();

        $now = date('Y-m-d H:i:s');
        foreach ($lines as $position => $line) {
            $this->database->table('tipo_servicio_costos_conceptos')->insert([
                'empresa_id' => $companyId,
                'tipo_servicio_id' => $serviceTypeId,
                'concepto_id' => $line['concepto_id'],
                'cantidad' => $line['cantidad'],
                'orden' => $position + 1,
                'created_at' => $now,
            ]);
        }
    }

    /**
     * @param array<string,mixed> $row
     *
     * @return array{id:int,nombre:string,categoria:string,unidad:string,importe_unitario:string,permite_editar_importe:bool,activo:bool}
     */
    private function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'nombre' => (string) $row['nombre'],
            'categoria' => (string) $row['categoria'],
            'unidad' => (string) $row['unidad'],
            'importe_unitario' => (string) $row['importe_unitario'],
            'permite_editar_importe' => (bool) $row['permite_editar_importe'],
            'activo' => (bool) $row['activo'],
        ];
    }

    private function assertUniqueName(int $companyId, string $name, ?int $exceptId): void
    {
        $builder = $this->database->table('costos_conceptos')
            ->where('empresa_id', $companyId)
            ->where('nombre', $name);
        if ($exceptId !== null) {
            $builder->where('id !=', $exceptId);
        }

        if ($builder->countAllResults() > 0) {
            throw new DomainException('Ya existe un concepto de costo con ese nombre en la empresa.');
        }
    }
}
