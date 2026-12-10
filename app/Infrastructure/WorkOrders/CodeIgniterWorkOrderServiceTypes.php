<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\WorkOrders\Port\WorkOrderServiceTypes;
use CodeIgniter\Database\BaseConnection;

/**
 * Lee el catálogo de servicios de mantenimiento.
 *
 * `tipos_servicio.codigo` es único en todo el sistema. En instalaciones que ya
 * tienen la columna `empresa_id`, un servicio global se reconoce porque la
 * empresa es NULL; si la columna no existe, el catálogo es enteramente global.
 */
final readonly class CodeIgniterWorkOrderServiceTypes implements WorkOrderServiceTypes
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function activeIdByCode(int $companyId, string $code): ?int
    {
        $builder = $this->database->table('tipos_servicio')
            ->select('id')
            ->where('codigo', $code)
            ->where('activo', 1);

        if ($this->database->fieldExists('empresa_id', 'tipos_servicio')) {
            $builder->groupStart()
                ->where('empresa_id', $companyId)
                ->orWhere('empresa_id', null)
                ->groupEnd();
        }

        $row = $builder->get()->getRowArray();

        return $row === null ? null : (int) $row['id'];
    }
}
