<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\EmisorFiscal;

/**
 * Persistencia del emisor fiscal de una empresa: lectura y guardado (upsert
 * por `empresa_id`, siempre activo).
 *
 * Complementa a `EmisorFiscalReader` sin duplicar la lectura: el mismo
 * adaptador de infraestructura responde ambos puertos con la misma consulta.
 */
interface EmisorFiscalStore
{
    public function find(int $companyId): ?EmisorFiscal;

    public function save(int $companyId, EmisorFiscal $emisor): void;
}
