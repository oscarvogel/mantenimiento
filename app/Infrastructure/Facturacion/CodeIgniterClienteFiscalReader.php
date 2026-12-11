<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\ClienteFiscal;
use App\Application\Facturacion\Port\ClienteFiscalReader;
use CodeIgniter\Database\BaseConnection;

/**
 * Lee los datos fiscales del receptor desde el padrón compartido `clientes`,
 * siempre dentro de la empresa.
 *
 * La condición de IVA y el tipo de documento nacieron con la migración de H1
 * y son nullables: un cliente incompleto se devuelve con sus null y el caso
 * de uso decide que no puede facturarse. Un cliente dado de baja lógica no se
 * resuelve.
 */
final class CodeIgniterClienteFiscalReader implements ClienteFiscalReader
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function find(int $companyId, int $clienteId): ?ClienteFiscal
    {
        if ($companyId <= 0 || $clienteId <= 0) {
            return null;
        }

        $row = $this->database->table('clientes')
            ->select('id, nombre, identificacion_fiscal, identificacion_fiscal_tipo, condicion_iva_receptor_id')
            ->where('empresa_id', $companyId)
            ->where('id', $clienteId)
            ->where('deleted_at', null)
            ->get()
            ->getRowArray();

        if ($row === null) {
            return null;
        }

        return new ClienteFiscal(
            id: (int) $row['id'],
            nombre: (string) $row['nombre'],
            identificacionFiscal: $row['identificacion_fiscal'] === null ? null : (string) $row['identificacion_fiscal'],
            identificacionFiscalTipo: $row['identificacion_fiscal_tipo'] === null ? null : (int) $row['identificacion_fiscal_tipo'],
            condicionIvaReceptorId: $row['condicion_iva_receptor_id'] === null ? null : (int) $row['condicion_iva_receptor_id'],
        );
    }
}
