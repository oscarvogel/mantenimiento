<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\Port\AlicuotaIvaAdmin;
use CodeIgniter\Database\BaseConnection;

/**
 * Carga idempotente de alícuotas estándar en
 * `facturacion_referencias_contables`: inserta solo los `codigo_arca` que
 * faltan para la empresa y nunca pisa una fila existente.
 */
final class CodeIgniterAlicuotaIvaAdmin implements AlicuotaIvaAdmin
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function cargarEstandares(int $companyId, array $estandares): int
    {
        if ($companyId <= 0) {
            return 0;
        }

        $insertadas = 0;
        $now = date('Y-m-d H:i:s');

        foreach ($estandares as $codigo => $alicuota) {
            $codigo = (int) $codigo;
            $exists = $this->database->table('facturacion_referencias_contables')
                ->where('empresa_id', $companyId)
                ->where('codigo_arca', $codigo)
                ->countAllResults();

            if ($exists) {
                continue;
            }

            $this->database->table('facturacion_referencias_contables')->insert([
                'empresa_id' => $companyId,
                'codigo_arca' => $codigo,
                'nombre' => (string) $alicuota['nombre'],
                'porcentaje' => (string) $alicuota['porcentaje'],
                'activo' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $insertadas++;
        }

        return $insertadas;
    }
}
