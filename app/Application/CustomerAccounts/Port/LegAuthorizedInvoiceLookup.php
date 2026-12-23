<?php

declare(strict_types=1);

namespace App\Application\CustomerAccounts\Port;

use App\Application\CustomerAccounts\LegAuthorizedInvoice;

/**
 * Contrato de lectura con Facturación: el comprobante autorizado que ya está
 * vinculado a un tramo, para revalidar en servidor la formalización con
 * factura electrónica (#662). No escribe en Facturación.
 */
interface LegAuthorizedInvoiceLookup
{
    public function findLinked(int $companyId, int $legId, int $comprobanteId): ?LegAuthorizedInvoice;
}
