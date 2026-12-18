<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot;

use App\Application\Chatbot\Port\EntityLookup;
use App\Application\Identity\ActorContext;
use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

final class CodeIgniterEntityLookup implements EntityLookup
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function search(ActorContext $actor, string $type, string $query, int $limit): array
    {
        // Cada proyección declara explícitamente la columna de alcance o el padrón compartido por empresa.
        [$table, $fields, $branch] = match ($type) {
            'equipo' => ['equipos', ['r.codigo', 'r.patente', 'r.chasis'], 'r.sucursal_id'],
            'chofer' => ['empleados', ['r.nombre', 'r.apellido'], null],
            'cliente' => ['clientes', ['r.nombre', 'r.identificacion_fiscal'], null],
            'viaje' => ['viajes_operativos', ['r.numero'], 'r.sucursal_id'],
            'ot' => ['ordenes_trabajo', ['r.numero'], 'r.sucursal_id'],
            'lectura' => ['lecturas_equipo', ['r.fecha_lectura'], 'e.sucursal_id'],
            'plan' => ['planes_mantenimiento', ['e.codigo', 'e.patente'], 'e.sucursal_id'],
            'neumatico' => ['neumaticos', ['r.numero'], 'r.sucursal_id'],
            'comprobante' => ['comprobantes_venta', ['r.numero'], null],
            default => throw new InvalidArgumentException('Tipo de registro desconocido.'),
        };
        if ($actor->companyId() === null || ($branch !== null && ! $actor->hasAllCompanyBranches() && $actor->branchIds() === [])) {
            return [];
        }

        $builder = $this->db->table($table . ' r')->select('r.id')->select(implode(', ', $fields))
            ->where('r.empresa_id', $actor->companyId());
        if ($branch !== null && ! $actor->hasAllCompanyBranches()) {
            $builder->whereIn($branch, $actor->branchIds());
        }
        if (in_array($type, ['equipo', 'plan', 'chofer', 'cliente'], true)) {
            $builder->where('r.deleted_at', null);
        }
        if (in_array($type, ['chofer', 'cliente', 'plan'], true)) {
            $builder->select('r.activo');
        }
        if (in_array($type, ['plan', 'lectura'], true)) {
            $builder->join('equipos e', 'e.id = r.equipo_id AND e.empresa_id = r.empresa_id')
                ->where('e.deleted_at', null);
        }
        if ($type === 'comprobante') {
            $builder->select('r.tipo_comprobante, r.punto_venta');
        }

        $byId = str_starts_with($query, '#');
        if ($byId) {
            $builder->where('r.id', (int) substr($query, 1));
        } else {
            $terms = $type === 'chofer' ? preg_split('/ +/', $query, 6) : [$query];
            foreach ($terms as $term) {
                $builder->groupStart();
                foreach ($fields as $field) {
                    $builder->orLike($field, trim($term));
                }
                $builder->groupEnd();
            }
        }

        $matches = [];
        foreach ($builder->orderBy('r.id', 'DESC')->limit($limit)->get()->getResultArray() as $row) {
            $references = array_map(static fn (string $field): string => trim((string) $row[substr($field, 2)]), $fields);
            if ($type === 'chofer') {
                $references = [trim(implode(' ', $references))];
            }

            $label = match ($type) {
                'equipo' => trim($row['codigo'] . ' ' . $row['patente']),
                'cliente' => $row['nombre'],
                'comprobante' => sprintf('Tipo %s · %s-%s', $row['tipo_comprobante'], $row['punto_venta'], $row['numero'] ?? 'pendiente'),
                default => trim(implode(' ', $references)),
            };
            $active = (bool) ($row['activo'] ?? true);
            $matches[] = [
                'id' => (int) $row['id'],
                'label' => sprintf('%s · #%d%s', $label, $row['id'], $active ? '' : ' (inactivo)'),
                // Un equipo identificado por patente no identifica por sí mismo un plan.
                'exact' => $active && ($byId || ($type !== 'plan'
                    && in_array(mb_strtolower($query), array_map('mb_strtolower', $references), true))),
            ];
        }

        return $matches;
    }
}
