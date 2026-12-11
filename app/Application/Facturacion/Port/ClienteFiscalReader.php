<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ClienteFiscal;

/**
 * Lectura de los datos fiscales de un cliente para facturar.
 *
 * Filtra siempre por `empresa_id`: un cliente de otra empresa se comporta
 * como inexistente. No es un repositorio de clientes del contexto: es un
 * contrato de lectura acotado a lo que Facturación necesita del padrón.
 */
interface ClienteFiscalReader
{
    public function find(int $companyId, int $clienteId): ?ClienteFiscal;
}
