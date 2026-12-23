<?php

declare(strict_types=1);

namespace App\Infrastructure\CustomerAccounts;

use App\Application\CustomerAccounts\LegAuthorizedInvoice;
use App\Application\CustomerAccounts\Port\LegAuthorizedInvoiceLookup;
use CodeIgniter\Database\BaseConnection;

/**
 * Adaptador del contrato de lectura con Facturación (#662). Busca el vínculo
 * tramo ↔ comprobante en `comprobantes_venta_viajes` y solo devuelve el
 * comprobante si sigue `AUTORIZADO`, no anulado y con número.
 */
final class CodeIgniterLegAuthorizedInvoiceLookup implements LegAuthorizedInvoiceLookup
{
    public function __construct(private readonly BaseConnection $database)
    {
    }

    public function findLinked(int $companyId, int $legId, int $comprobanteId): ?LegAuthorizedInvoice
    {
        if (! $this->database->tableExists('comprobantes_venta_viajes') || ! $this->database->tableExists('comprobantes_venta')) {
            return null;
        }

        $links = $this->database->prefixTable('comprobantes_venta_viajes');
        $invoices = $this->database->prefixTable('comprobantes_venta');
        $sql = 'SELECT ce.id, ce.tipo_comprobante, ce.punto_venta, ce.numero, ce.fecha, ce.moneda, ce.cotizacion, ce.imp_total'
            . ' FROM ' . $links . ' cv'
            . ' JOIN ' . $invoices . ' ce ON ce.empresa_id = cv.empresa_id AND ce.id = cv.comprobante_id'
            . " WHERE cv.empresa_id = ? AND cv.tramo_id = ? AND cv.comprobante_id = ?"
            . " AND ce.estado = 'AUTORIZADO' AND ce.anulado = 0 AND ce.numero IS NOT NULL";

        $row = $this->database->query($sql, [$companyId, $legId, $comprobanteId])->getRowArray();
        if ($row === null) {
            return null;
        }
        $mapped = AuthorizedInvoiceMapping::map(
            $row['tipo_comprobante'] ?? null,
            $row['punto_venta'] ?? null,
            $row['numero'] ?? null,
            $row['fecha'] ?? null,
            $row['moneda'] ?? null,
            $row['cotizacion'] ?? null,
            $row['imp_total'] ?? null,
        );
        if ($mapped === null) {
            return null;
        }

        return new LegAuthorizedInvoice(
            (int) $row['id'],
            $mapped['tipo'],
            $mapped['numero_documento'],
            $mapped['fecha'],
            $mapped['moneda'],
            $mapped['cotizacion'],
        );
    }
}
