<?php

declare(strict_types=1);

namespace App\Infrastructure\WorkOrders;

use App\Application\Neumaticos\Port\GomeriaOrderHistory;
use CodeIgniter\Database\BaseConnection;

/**
 * Lee las órdenes de gomería de un neumático desde el vínculo que custodia
 * WorkOrders. Solo consulta; la escritura vive en `OpenGomeriaWorkOrder`.
 */
final readonly class CodeIgniterNeumaticGomeriaOrderHistory implements GomeriaOrderHistory
{
    public function __construct(private BaseConnection $database)
    {
    }

    public function forNeumatic(int $companyId, int $neumaticId): array
    {
        if (! $this->database->tableExists('orden_neumaticos')) {
            return [];
        }

        $rows = $this->database->table('orden_neumaticos on')
            ->select('o.id, o.numero, o.fecha_apertura, o.estado')
            ->join('ordenes_trabajo o', 'o.id = on.orden_id AND o.empresa_id = on.empresa_id', 'inner')
            ->where('on.empresa_id', $companyId)
            ->where('on.neumatico_id', $neumaticId)
            ->orderBy('o.fecha_apertura', 'DESC')
            ->orderBy('o.id', 'DESC')
            ->get()->getResultArray();

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'number' => (string) $row['numero'],
            'openedAt' => (string) $row['fecha_apertura'],
            'status' => (string) $row['estado'],
        ], $rows);
    }
}
