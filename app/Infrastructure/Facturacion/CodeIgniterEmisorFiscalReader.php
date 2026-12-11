<?php

declare(strict_types=1);

namespace App\Infrastructure\Facturacion;

use App\Application\Facturacion\EmisorFiscal;
use App\Application\Facturacion\Port\EmisorFiscalReader;
use CodeIgniter\Database\BaseConnection;

/**
 * Lee el emisor fiscal de la empresa desde `facturacion_emisores`.
 *
 * El scope es siempre la empresa del actor y `activo = 1`. Un CUIT inválido se
 * trata como inexistente: la emisión no se bloquea por eso (el snapshot queda
 * vacío), pero jamás se construye un QR con un CUIT que no tiene 11 dígitos.
 */
final class CodeIgniterEmisorFiscalReader implements EmisorFiscalReader
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function find(int $companyId): ?EmisorFiscal
    {
        if ($companyId <= 0 || ! $this->database->tableExists('facturacion_emisores')) {
            return null;
        }

        $row = $this->database->table('facturacion_emisores')
            ->select('cuit, razon_social, nombre_fantasia, domicilio, localidad, provincia, codigo_postal, condicion_iva_id, ingresos_brutos, inicio_actividades')
            ->where('empresa_id', $companyId)
            ->where('activo', 1)
            ->get()
            ->getRowArray();

        if ($row === null || preg_match('/^\d{11}$/', (string) $row['cuit']) !== 1) {
            return null;
        }

        return new EmisorFiscal(
            cuit: (string) $row['cuit'],
            razonSocial: (string) $row['razon_social'],
            nombreFantasia: $row['nombre_fantasia'] === null ? null : (string) $row['nombre_fantasia'],
            domicilio: (string) $row['domicilio'],
            localidad: (string) $row['localidad'],
            provincia: (string) $row['provincia'],
            codigoPostal: (string) $row['codigo_postal'],
            condicionIvaId: (int) $row['condicion_iva_id'],
            ingresosBrutos: $row['ingresos_brutos'] === null ? null : (string) $row['ingresos_brutos'],
            inicioActividades: $row['inicio_actividades'] === null
                ? null
                : substr((string) $row['inicio_actividades'], 0, 10),
        );
    }
}
