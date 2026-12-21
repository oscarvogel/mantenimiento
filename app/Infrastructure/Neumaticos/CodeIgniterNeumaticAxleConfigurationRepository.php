<?php

declare(strict_types=1);

namespace App\Infrastructure\Neumaticos;

use App\Application\Neumaticos\Port\NeumaticAxleConfigurationRepository;
use App\Domain\Neumaticos\NeumaticAxleLayout;
use CodeIgniter\Database\BaseConnection;

/**
 * Persiste la configuración de ejes por equipo en `neumatico_armado_ejes`.
 *
 * `replace()` no abre transacción: la abre `SaveNeumaticAxleConfiguration` con
 * `NeumaticsUnitOfWork` para que el borrado y la inserción sean atómicos.
 */
final class CodeIgniterNeumaticAxleConfigurationRepository implements NeumaticAxleConfigurationRepository
{
    private const DATETIME = 'Y-m-d H:i:s';

    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function forEquipment(int $companyId, int $equipmentId): ?NeumaticAxleLayout
    {
        $rows = $this->database->table('neumatico_armado_ejes')
            ->select('eje, tipo')
            ->where('empresa_id', $companyId)
            ->where('equipo_id', $equipmentId)
            ->orderBy('eje', 'ASC')
            ->get()->getResultArray();
        if ($rows === []) {
            return null;
        }

        $types = [];
        foreach ($rows as $row) {
            $types[(int) $row['eje']] = (string) $row['tipo'];
        }

        return NeumaticAxleLayout::fromAxles($types);
    }

    public function replace(int $companyId, int $equipmentId, NeumaticAxleLayout $layout, int $actorUserId): void
    {
        $now = date(self::DATETIME);
        $this->database->table('neumatico_armado_ejes')
            ->where('empresa_id', $companyId)
            ->where('equipo_id', $equipmentId)
            ->delete();

        $rows = [];
        foreach ($layout->axles() as $axle => $type) {
            $rows[] = [
                'empresa_id' => $companyId,
                'equipo_id' => $equipmentId,
                'eje' => $axle,
                'tipo' => $type,
                'created_at' => $now,
                'created_by' => $actorUserId,
                'updated_at' => $now,
                'updated_by' => $actorUserId,
            ];
        }
        if ($rows !== []) {
            $this->database->table('neumatico_armado_ejes')->insertBatch($rows);
        }
    }
}
